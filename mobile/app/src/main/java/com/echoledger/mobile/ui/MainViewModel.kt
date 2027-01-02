package com.echoledger.mobile.ui

import android.app.Application
import android.os.Build
import androidx.lifecycle.AndroidViewModel
import androidx.lifecycle.viewModelScope
import com.echoledger.mobile.BuildConfig
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.calls.Decisions
import com.echoledger.mobile.core.Languages
import com.echoledger.mobile.core.Organise
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.core.PairingPayload
import com.echoledger.mobile.core.SettingsTransfer
import com.echoledger.mobile.core.SignIn
import com.echoledger.mobile.data.AndroidReleaseDto
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.BinItemDto
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.data.SearchItemDto
import com.echoledger.mobile.data.SecurityResponse
import com.echoledger.mobile.data.SessionDetailDto
import com.echoledger.mobile.data.ShareLinkDto
import com.echoledger.mobile.data.StorageDto
import com.echoledger.mobile.data.TranscriptDto
import com.echoledger.mobile.data.TranscriptViewsDto
import com.echoledger.mobile.data.asSeenBy
import com.echoledger.mobile.data.isReadableBy
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.NotPairedException
import com.echoledger.mobile.net.SignOutWorker
import com.echoledger.mobile.net.UploadWorker
import com.echoledger.mobile.privilege.HelperConnection
import com.echoledger.mobile.update.SelfUpdate
import com.echoledger.mobile.update.UpdatePrefs
import com.echoledger.mobile.update.UpdateStatus
import com.echoledger.mobile.widget.WidgetStateStore
import java.io.File
import java.io.IOException
import kotlin.coroutines.resume
import kotlin.coroutines.resumeWithException
import kotlinx.coroutines.CompletableJob
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.async
import kotlinx.coroutines.awaitAll
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.delay
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.isActive
import kotlinx.coroutines.joinAll
import kotlinx.coroutines.launch
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull

/** The stored settings, or the fact that they have not been read yet (a cold start reads DataStore after the first frame). */
sealed interface SettingsState {
    data object Loading : SettingsState

    data class Loaded(val settings: AppSettings) : SettingsState
}

class MainViewModel(app: Application) : AndroidViewModel(app) {
    private val graph = (app as EchoLedgerApp).graph

    val settingsState: StateFlow<SettingsState> = graph.settings.settings
        .map<AppSettings, SettingsState> { SettingsState.Loaded(it) }
        .stateIn(viewModelScope, SharingStarted.Eagerly, SettingsState.Loading)

    /** The stored settings once loaded; the defaults until then (use [settingsState] to tell the two apart). */
    val settings: StateFlow<AppSettings> = settingsState
        .map { (it as? SettingsState.Loaded)?.settings ?: AppSettings() }
        .stateIn(viewModelScope, SharingStarted.Eagerly, AppSettings())
    val library: StateFlow<List<LibraryItem>> = graph.library.items

    /** The person's calls still waiting for Keep or Discard on any device (since 2.0.0-p): Needs you lists them. */
    val libraryWaiting: StateFlow<List<LibraryItem>> = graph.library.waiting

    /** When [refreshQuietly] last read the waiting calls (elapsed realtime); null before it has. */
    @Volatile private var waitingReadAt: Long? = null
    val helper: StateFlow<HelperConnection.State> = graph.helper.state

    /** The recordings that wait on this phone as they were read last, in which sign-in that was, and whose. */
    private class Waiting(val recordings: List<LocalRecording>, val signIns: Long, val whose: Owner?)

    private val _pending = MutableStateFlow(Waiting(emptyList(), 0, null))

    /**
     * The recordings that wait on this phone, each as the person signed in here may see it ([asSeenBy]), in one step with the
     * [settings] that say who that is. A sign-in marks those of the person before it on the storage and saves its key then: a list
     * that was read before it has the same marks here, so that nothing of theirs shows until it is read again.
     */
    val pending: StateFlow<List<LocalRecording>> =
        combine(_pending, settings.map { it.signIns to it.reader }.distinctUntilChanged()) { read, (signIns, reader) ->
            val all = if (reader == null || read.signIns == signIns) read.recordings else Owner.marked(read.recordings, read.whose, reader)
            all.map { it.asSeenBy(reader) }
        }.stateIn(viewModelScope, SharingStarted.Eagerly, emptyList())

    /**
     * This phone's missed recordings (since v1.8): Activity's items with their fix button, only the signed-in account's
     * (as recordings made under another account wait for it).
     */
    val missed: StateFlow<List<com.echoledger.mobile.calls.MissedItem>> =
        combine(com.echoledger.mobile.calls.MissedRecordingStore.items, settings) { items, s ->
            com.echoledger.mobile.calls.MissedRecordingStore.forAccount(items, s.account)
        }.stateIn(viewModelScope, SharingStarted.Eagerly, emptyList())

    private val _clients = MutableStateFlow<List<ClientDto>>(emptyList())

    /** The projects of the default list: every one that isn't archived (UX-09), as `GET /api/clients` lists them. */
    val clients: StateFlow<List<ClientDto>> = _clients.asStateFlow()

    private val _archivedClients = MutableStateFlow<List<ClientDto>>(emptyList())

    /** The archived projects and their subprojects (UX-09, 2.0.0-ai), listed under Archived; empty on an older server. */
    val archivedClients: StateFlow<List<ClientDto>> = _archivedClients.asStateFlow()

    private val _archiveSupported = MutableStateFlow(false)

    /** Whether the server's projects say when they were archived (2.0.0-ai): only then are Archive and Unarchive offered. */
    val archiveSupported: StateFlow<Boolean> = _archiveSupported.asStateFlow()

    /** The Projects list's sort and Recent while the account isn't known: kept for this session only (UX-09). */
    private val _projectSortNow = MutableStateFlow(com.echoledger.mobile.ui.v2.workspace.ProjectSort.Name)
    val projectSortNow: StateFlow<com.echoledger.mobile.ui.v2.workspace.ProjectSort> = _projectSortNow.asStateFlow()
    private val _recentProjectsNow = MutableStateFlow<List<String>>(emptyList())
    val recentProjectsNow: StateFlow<List<String>> = _recentProjectsNow.asStateFlow()

    private val _message = MutableStateFlow<String?>(null)
    val message: StateFlow<String?> = _message.asStateFlow()

    private val _busy = MutableStateFlow(false)
    val busy: StateFlow<Boolean> = _busy.asStateFlow()

    /** Where the current message goes when tapped (since v1.6.1); null when it is about nothing in particular. */
    private val _messageTarget = MutableStateFlow<com.echoledger.mobile.core.NoticeTarget?>(null)
    val messageTarget: StateFlow<com.echoledger.mobile.core.NoticeTarget?> = _messageTarget.asStateFlow()

    /** A message that leads somewhere when tapped. */
    fun say(text: String, target: com.echoledger.mobile.core.NoticeTarget?) {
        _messageTarget.value = target
        _message.value = text
    }

    fun consumeMessage() {
        _messageTarget.value = null
        _message.value = null
    }

    private val localReload = MutableStateFlow(0)

    init {
        // The Record tab's waiting / uploading cards follow the store while the tab stays open (A6.M12). One loader
        // for every trigger: a newer trigger cancels an older load, so a slow stale read can never overwrite the list.
        viewModelScope.launch {
            combine(graph.recordings.changes, localReload) { _, _ -> Unit }.collectLatest {
                _pending.value = withContext(Dispatchers.IO) {
                    // Who is here first, then what waits: a sign-in marks the recordings before its key is there.
                    val now = graph.settings.current()
                    val whose = now.account ?: now.serverUrl?.let { Owner.of(it, null) }
                    Waiting(graph.recordings.all().filter { it.state != "uploaded" }, now.signIns, whose)
                }
            }
        }
        // Work that changed what the server counts (a call's end, an upload, a delete) reads Activity's number again (UX-08).
        viewModelScope.launch { com.echoledger.mobile.notify.BadgeRefresh.asks.drop(1).collect { refreshBadge() } }
        SelfUpdate.restore(app)
        // My views are the account's own (the server, the email and the workspace), as this sign-in's account read
        // says (confirmViews). Until it has, only this sign-in's remembered copy shows, and nothing is sent or read.
        viewModelScope.launch {
            graph.settings.settings.map { com.echoledger.mobile.data.SavedViewsRepository.signIn(it) }.distinctUntilChanged()
                .collect { signIn -> graph.views.use(graph.views.lastAccount(signIn), confirmed = false) }
        }
    }

    /** My views (contract 2.0.0-p): the account's saved filter sets, in their order; empty until the account is known. */
    val savedViews: StateFlow<List<com.echoledger.mobile.data.MyView>> = graph.views.views

    /** Whether My views can show and change (the account is known). */
    val savedViewsReady: StateFlow<Boolean> = graph.views.ready

    /** A change to My views the server refused for good: given back or dropped, and said once. */
    val viewProblems: kotlinx.coroutines.flow.SharedFlow<com.echoledger.mobile.data.ViewProblem> = graph.views.problems

    /** Makes one of My views; throws [com.echoledger.mobile.data.ViewError] when it can't be made. */
    fun createView(name: String, spec: com.echoledger.mobile.data.ViewSpec): com.echoledger.mobile.data.MyView =
        graph.views.create(name, spec)

    fun renameView(id: String, name: String) = graph.views.rename(id, name)

    fun updateView(id: String, spec: com.echoledger.mobile.data.ViewSpec) = graph.views.update(id, spec)

    fun deleteView(id: String) = graph.views.remove(id)

    fun moveView(id: String, delta: Int) = graph.views.move(id, delta)

    /**
     * Signed out, or somebody else signs in over the person who is here: the projects and the lists of that person go, and what
     * a network call still on its way brings back for them is dropped ([sameAccount]); so does all the phone kept for them
     * beside the settings ([com.echoledger.mobile.account.LastPerson.forget]). On the main thread, as every write of the
     * projects and the lists is, so a check and its write never have a sign-out between them.
     */
    private suspend fun forgetAccount() = withContext(Dispatchers.Main.immediate) {
        newAccount()
        firstDaySync.reset()
        _syncedAccount.value = null
        com.echoledger.mobile.account.LastPerson.forget(getApplication())
    }

    /**
     * Both steps of a sign-out: the settings, then all else of the person who was here ([forgetAccount]). The second one comes
     * also when the screen it was asked on is closed meanwhile. With [signIn], the phone's count of sign-ins taken before a server
     * was asked and said that it is over, only while that one is still here: false once the person has signed out or somebody
     * has signed in since, and nothing changes. [tellServer]: it was ended here, and its server hears of it.
     */
    private suspend fun signOutHere(signIn: Long? = null, tellServer: Boolean = false): Boolean = withContext(NonCancellable) {
        if (!graph.settings.clearPairing(signIn, tellServer)) return@withContext false
        graph.invalidateApi()
        forgetAccount()
        if (tellServer) SignOutWorker.start(getApplication())
        true
    }

    /** Another account from now on (a sign-out, or a sign-in's start): its projects and lists go. Main thread only. */
    private fun newAccount() {
        graph.accountEpoch.incrementAndGet()
        confirmedLanguage = null
        _clients.value = emptyList()
        _archivedClients.value = emptyList()
        _archiveSupported.value = false
        _projectSortNow.value = com.echoledger.mobile.ui.v2.workspace.ProjectSort.Name
        _recentProjectsNow.value = emptyList()
        _lists.value = emptyList()
        // One account's Activity number never shows for the next (UX-08): it is read again for it.
        _badge.value = null
        _activityItems.value = null
    }

    /**
     * Writes the projects or the lists after a network call: on the main thread, and only when no sign-out or sign-in
     * came since [epoch] (taken before the call). The check and the write run together there, where every sign-out
     * runs too ([forgetAccount]), so the last person's project or list never comes back.
     */
    private suspend fun sameAccount(epoch: Int, write: () -> Unit) = withContext(Dispatchers.Main.immediate) {
        if (epoch == graph.accountEpoch.get()) write()
    }

    /** Whether the account is still the one of [epoch] (for a read again that guards its own write). */
    private fun stillAccount(epoch: Int): Boolean = epoch == graph.accountEpoch.get()

    /** After a library sync: My views sent and read again when the sync's `views_version` is not the copy's. */
    private suspend fun syncViews() {
        runCatching { confirmViews() }
        runCatching { graph.views.sync(graph.library.viewsVersion.value) }
    }

    /**
     * Whose My views are, from this sign-in's own account read (`GET /api/account`: the email and the workspace), never
     * from what the settings kept of an earlier sign-in. Asked once a sign-in, until it answers. An answer for an
     * earlier sign-in (read with its token, still on its way when the next one began) confirms nothing.
     */
    private suspend fun confirmViews() {
        val before = graph.settings.current()
        val signIn = com.echoledger.mobile.data.SavedViewsRepository.signIn(before) ?: return
        if (graph.views.confirmedFor(signIn)) return
        val answer = withContext(Dispatchers.IO) { graph.api()?.account() } ?: return
        val key = com.echoledger.mobile.data.SavedViewsRepository.accountKey(before.serverUrl, answer.email, answer.workspace?.id) ?: return
        if (com.echoledger.mobile.data.SavedViewsRepository.signIn(graph.settings.current()) == signIn) graph.views.confirm(signIn, key)
    }

    /** Since v1.5: the website build's own updates (the Google Play build always stays idle). */
    val updateStatus: StateFlow<UpdateStatus> = SelfUpdate.status

    private val _updateHiddenCode = MutableStateFlow(UpdatePrefs(app).hiddenCode)
    val updateHiddenCode: StateFlow<Int> = _updateHiddenCode.asStateFlow()

    fun checkForUpdates() = viewModelScope.launch { SelfUpdate.check(getApplication(), graph.api(), force = true) }

    fun installUpdate(release: AndroidReleaseDto) = viewModelScope.launch {
        val api = graph.api() ?: return@launch
        SelfUpdate.install(getApplication(), api, release)
    }

    /** Closes the Record tab's banner for this version; Settings → About still offers it. */
    fun hideUpdateBanner(release: AndroidReleaseDto) {
        UpdatePrefs(getApplication()).hiddenCode = release.code
        _updateHiddenCode.value = release.code
    }

    fun reloadLocal() {
        localReload.update { it + 1 }
    }

    fun showMessage(text: String) {
        _message.value = text
    }

    /** Pairs from the manual form: server address + one-time code, or the QR text pasted into the code field. */
    fun pair(serverUrl: String, codeOrPayload: String, deviceName: String) {
        val input = codeOrPayload.trim()
        if (input.startsWith("{")) {
            val payload = PairingPayload.parse(input)
            if (payload == null) showMessage(NOT_A_PAIRING_QR) else pairWith(payload, deviceName)
        } else {
            pairWith(PairingPayload(serverUrl.trim().trimEnd('/'), input, emptyList()), deviceName)
        }
    }

    /** Pairs with a scanned (or pasted) QR payload. Its pins already protect the registration request itself. */
    fun pairWith(payload: PairingPayload, deviceName: String) = viewModelScope.launch {
        _busy.value = true
        try {
            val name = deviceName.ifBlank { "${Build.MANUFACTURER} ${Build.MODEL}".trim() }
            val response = withContext(Dispatchers.IO) {
                ApiClient(
                    payload.url,
                    payload.pins,
                    token = null
                ).register(payload.code, name, BuildConfig.VERSION_NAME, Build.VERSION.RELEASE, installId())
            }
            finishSignIn(payload.url, payload.pins, response)
            _message.value = "Signed in to ${payload.url.removePrefix("https://")}"
        } catch (e: Exception) {
            _message.value = com.echoledger.mobile.core.Problems.text(e, "Could not sign in")
        } finally {
            _busy.value = false
        }
    }

    /**
     * What a pairing and every sign-in end with: the token (Keystore-encrypted), the server and its config. [language] is
     * the one a new account was made in: the phone keeps speaking it, and the account is told.
     */
    private suspend fun finishSignIn(
        serverUrl: String,
        pins: List<String>,
        response: com.echoledger.mobile.data.RegisterResponse,
        email: String? = null,
        language: String? = null
    ) {
        val previous = graph.settings.current().let { it.account ?: it.serverUrl?.let { url -> Owner.of(url, null) } }
        // Since v1.5: whose account this is (the typed email, else the server's answer: keepAccount; an older server has none).
        val whose = Owner.of(serverUrl, email)
        // Surely somebody else: another server, or two known emails. Unclear while one of the two is not known yet.
        val another = previous != null && !previous.mayUploadAs(whose) && !whose.mayUploadAs(previous)
        // Surely the same person, over their own sign-in or after it: what is theirs on this phone stays. For anybody else, and
        // for one nobody knows yet, the last person is signed out first, as with Sign out.
        val same = Owner.samePerson(previous, whose)
        // A new sign-in shows no one's views until its own account read says whose they are (confirmViews), and is
        // counted before its token is saved: an account read of the sign-in before it, landing from now on, confirms
        // nothing. The last sign-in's token goes in the same write, and none is here again until the phone names this
        // account and what was made under another one is marked as that one's.
        graph.views.use(null)
        // No project or list of the last sign-in stays, nor comes back from a read still on its way. It is over, whatever becomes
        // of this one: its server hears of it.
        if (same) {
            graph.settings.dropToken { it.copy(signIns = it.signIns + 1) }
            graph.invalidateApi()
            withContext(Dispatchers.Main.immediate) { newAccount() }
            SignOutWorker.start(getApplication())
        } else {
            signOutHere(tellServer = true)
        }
        val epoch = graph.accountEpoch.get()
        val dictated = com.echoledger.mobile.dictation.DictationHistory.of(getApplication())
        // Recordings made under another account wait for it instead of uploading into this one; while nobody can say whether
        // it is another one, those in a project go only with their project. Looked at again once the phone names this
        // account, for one that was just being saved.
        withContext(Dispatchers.IO) {
            fun mark() {
                val here = graph.recordings.all()
                val marked = Owner.stamp(here, previous, whose) + Owner.stampUnsure(here, previous, whose)
                marked.forEach { made -> graph.recordings.update(made.id) { it.copy(owner = it.owner ?: made.owner) } }
                // And the pictures picked for their calls.
                com.echoledger.mobile.calls.CallShotsStore.stamp(getApplication(), previous, whose)
            }
            mark()
            // Missed recordings found under the other account stay with it too (since v1.8).
            com.echoledger.mobile.calls.MissedRecordingStore.stamp(getApplication(), previous, whose)
            // Dictated texts that name nobody yet are marked as theirs too.
            dictated.settle()
            graph.settings.dropToken { it.copy(account = whose) }
            mark()
        }
        // The server's list wins over the QR's: the QR may be older than the server's last change (an emptied list).
        val finalPins = com.echoledger.mobile.net.Pins.fromServer(pins, response.config.pins)
        // The token, its server and whose it is are one write, and the sign-in is counted again with it: a read begun
        // between the two counts confirms nothing either (confirmViews).
        graph.settings.saveToken(response.token) {
            it.copy(
                signIns = it.signIns + 1,
                account = whose,
                // Another account's project is not one of this one's. The same person keeps theirs; one that stays while it is
                // unclear goes with the server's first no to a new recording (UploadWorker, the captions).
                clientId = if (another) null else it.clientId,
                serverUrl = serverUrl,
                pins = finalPins,
                deviceId = response.device.id,
                deviceName = response.device.name,
                serverApiVersion = response.config.apiVersion,
                // The last account's language, colour, private-calls switch and bottom bar go: this one's are read below
                // (no flash of the old one), and a switch or bar choice the last account didn't send yet is never sent for
                // this one. A new account speaks the language it was made in from its first screen.
                accountLanguage = language,
                avatarColor = null,
                accountPrivateCalls = null,
                privateCallsPending = null,
                privateCallsMigrated = false,
                privateCallsNotice = false,
                phoneTabs = null,
                phoneTabsPending = null,
                sidebarVersion = null,
                markerTags = response.config.markers?.tags.orEmpty(),
                unsureStyle = response.config.unsure?.style ?: "brackets",
                unsureThreshold = response.config.unsure?.threshold ?: 0.5,
                unsureNote = response.config.unsure?.note ?: true,
                plan = com.echoledger.mobile.core.PlanState.from(response.config.plan, response.config.workspace)
            )
        }
        graph.invalidateApi()
        // When this is surely somebody else, no dictated text of the person before stays. Until that is known none is shown.
        withContext(Dispatchers.IO) { dictated.settle() }
        // One that was saved a moment before this one is over as well. And the home screen shows nothing of the last person.
        SignOutWorker.start(getApplication())
        WidgetStateStore.refresh(getApplication())
        // The server starts every account in English. Told beside the read below, never before it: this account's waiting
        // recordings go after that read, and must not wait longer for it.
        if (language != null) setAccountLanguage(language)
        val turn = languageTurn.get()
        val read = withContext(Dispatchers.IO) { runCatching { graph.api()?.account() }.getOrNull() }
        // Its language and colour at once (BE-06): the first screens speak the account's language. Beside a language just
        // told (above) the answer may still say English: no turn is that old, so it keeps no language.
        read?.let { keepAccount(it, if (language == null) turn else NO_TURN, epoch) }
        // Usage reports kept for this account (a sign-out came while they waited) go now.
        withContext(Dispatchers.IO) {
            if (com.echoledger.mobile.net.UsageQueue.of(getApplication()).all().isNotEmpty()) {
                com.echoledger.mobile.net.UsageWorker.schedule(getApplication())
            }
        }
        retryPending()
        refresh()
    }

    private fun deviceName(typed: String): String = typed.ifBlank { "${Build.MANUFACTURER} ${Build.MODEL}".trim() }

    /** Asked for the two-factor code after an email and password were right (since v1.5). */
    private val _otpNeeded = MutableStateFlow(false)
    val otpNeeded: StateFlow<Boolean> = _otpNeeded.asStateFlow()

    /** Signs this phone in with an account's email and password (and the two-factor code once asked). */
    fun signIn(serverUrl: String, email: String, password: String, otp: String?, typedName: String) = viewModelScope.launch {
        _busy.value = true
        val url = SignIn.serverUrl(serverUrl)
        try {
            val response = withContext(Dispatchers.IO) {
                ApiClient(url, emptyList(), token = null)
                    .signInWithPassword(email.trim(), password, otp, deviceName(typedName), BuildConfig.VERSION_NAME, Build.VERSION.RELEASE)
            }
            _otpNeeded.value = false
            finishSignIn(url, emptyList(), response, email.trim())
            _message.value = "Signed in as ${email.trim()}"
        } catch (e: com.echoledger.mobile.net.ApiException) {
            if (e.code == "otp_required") _otpNeeded.value = true
            _message.value = SignIn.message(e.code, e.message)
        } catch (e: Exception) {
            _message.value = com.echoledger.mobile.core.Problems.text(e, "Signing in failed")
        } finally {
            _busy.value = false
        }
    }

    // ---- The one sign-in flow (since v1.6, P1): email first, then password or an emailed code, new accounts too ----

    private val _signInState = MutableStateFlow(com.echoledger.mobile.core.SignInFlow.State())
    val signInState: StateFlow<com.echoledger.mobile.core.SignInFlow.State> = _signInState.asStateFlow()

    /** The server the sign-in uses: the build's default (production), unless one was typed under Advanced. */
    private val _signInServer = MutableStateFlow(defaultServer)
    val signInServer: StateFlow<String> = _signInServer.asStateFlow()

    fun setSignInServer(typed: String) {
        _signInServer.value = typed
    }

    private fun signInUrl(): String = SignIn.serverUrl(_signInServer.value.ifBlank { defaultServer })

    private fun installId(): String = com.echoledger.mobile.core.InstallId.get(getApplication())

    /** What the server's sign-in offers (Google, sign-up), read when the sign-in screen opens; null for an older server. */
    private val _authOptions = MutableStateFlow<com.echoledger.mobile.data.AuthOptionsDto?>(null)
    val authOptions: StateFlow<com.echoledger.mobile.data.AuthOptionsDto?> = _authOptions.asStateFlow()

    fun loadAuthOptions() = viewModelScope.launch {
        val url = signInUrl()
        if (url.length <= "https://".length) return@launch
        _authOptions.value = withContext(Dispatchers.IO) {
            runCatching { ApiClient(url, emptyList(), token = null).authOptions() }.getOrNull()
        }
    }

    fun signInEmail(email: String) {
        _signInState.update { it.copy(email = email, error = null) }
    }

    fun signInBack() {
        _signInState.update { com.echoledger.mobile.core.SignInFlow.back(it) }
    }

    private suspend fun <T> signInStep(block: suspend (ApiClient) -> T): T? {
        _busy.value = true
        return try {
            withContext(Dispatchers.IO) { block(ApiClient(signInUrl(), emptyList(), token = null)) }
        } catch (e: com.echoledger.mobile.net.ApiException) {
            if (e.code == "otp_required") {
                _signInState.update {
                    it.copy(
                        otpAfter =
                            it.step.takeIf { s ->
                                s != com.echoledger.mobile.core.SignInFlow.Step.OTP
                            } ?: it.otpAfter,
                        step = com.echoledger.mobile.core.SignInFlow.Step.OTP,
                        error = null
                    )
                }
            } else {
                _signInState.update { it.copy(error = com.echoledger.mobile.core.SignInFlow.message(e.code, e.message)) }
            }
            null
        } catch (e: IllegalArgumentException) {
            _signInState.update { it.copy(error = "Check the server address.") }
            null
        } catch (e: Exception) {
            _signInState.update { it.copy(error = "Can't reach the server. Check the connection and try again.") }
            null
        } finally {
            _busy.value = false
        }
    }

    /** "Continue" after the email. */
    fun signInContinue() = viewModelScope.launch {
        val state = _signInState.value
        if (!com.echoledger.mobile.core.SignInFlow.validEmail(state.email)) {
            _signInState.update { it.copy(error = "Enter your email address.") }
            return@launch
        }
        _busy.value = true
        val answer = try {
            withContext(Dispatchers.IO) { ApiClient(signInUrl(), emptyList(), token = null).authStart(state.email.trim()) }
        } catch (e: com.echoledger.mobile.net.ApiException) {
            _busy.value = false
            // A server older than v1.6 has no auth/start: its password sign-in, as before.
            if (e.status == 404 || e.status == 405) {
                _signInState.update { com.echoledger.mobile.core.SignInFlow.olderServer(it) }
            } else {
                _signInState.update { it.copy(error = com.echoledger.mobile.core.SignInFlow.message(e.code, e.message)) }
            }
            return@launch
        } catch (e: IllegalArgumentException) {
            _busy.value = false
            _signInState.update { it.copy(error = "Check the server address.") }
            return@launch
        } catch (e: Exception) {
            _busy.value = false
            _signInState.update { it.copy(error = "Can't reach the server. Check the connection and try again.") }
            return@launch
        }
        _busy.value = false
        val (next, action) = com.echoledger.mobile.core.SignInFlow.afterStart(state, answer)
        _signInState.value = next
        sendCodeFor(action)
    }

    private suspend fun sendCodeFor(action: com.echoledger.mobile.core.SignInFlow.Action) {
        val purpose = when (action) {
            com.echoledger.mobile.core.SignInFlow.Action.SEND_SIGN_IN_CODE -> "sign_in"
            com.echoledger.mobile.core.SignInFlow.Action.SEND_SIGN_UP_CODE -> "sign_up"
            com.echoledger.mobile.core.SignInFlow.Action.NONE -> return
        }
        val email = _signInState.value.email
        val sent = signInStep { it.authCode(email, purpose) } ?: return
        _signInState.update { it.copy(resendAtMs = android.os.SystemClock.elapsedRealtime() + sent.resendAfter * 1000L, error = null) }
    }

    /** "Email me a code" on the password step. */
    fun signInUseCode() = viewModelScope.launch {
        val (next, action) = com.echoledger.mobile.core.SignInFlow.useCode(_signInState.value)
        _signInState.value = next
        sendCodeFor(action)
    }

    /** "Send again" on the code step. */
    fun signInResend() = viewModelScope.launch {
        sendCodeFor(
            if (_signInState.value.newAccount) {
                com.echoledger.mobile.core.SignInFlow.Action.SEND_SIGN_UP_CODE
            } else {
                com.echoledger.mobile.core.SignInFlow.Action.SEND_SIGN_IN_CODE
            }
        )
    }

    /** The password (and the two-factor code once asked). */
    fun signInWithPassword(password: String, otp: String?) = viewModelScope.launch {
        val email = _signInState.value.email
        val response = signInStep {
            it.signInWithPassword(email, password, otp, deviceName(""), BuildConfig.VERSION_NAME, Build.VERSION.RELEASE, installId())
        } ?: return@launch
        finishSignIn(signInUrl(), emptyList(), response, email)
        _signInState.value = com.echoledger.mobile.core.SignInFlow.State()
        _message.value = "Signed in as $email"
    }

    /** The emailed code (and the two-factor code once asked). */
    fun signInWithCode(code: String, otp: String?) = viewModelScope.launch {
        val email = _signInState.value.email
        val result = signInStep {
            it.authCodeVerify(email, code.trim(), otp, deviceName(""), BuildConfig.VERSION_NAME, Build.VERSION.RELEASE, installId())
        } ?: return@launch
        when (result) {
            is ApiClient.CodeResult.SignedIn -> {
                finishSignIn(signInUrl(), emptyList(), result.response, email)
                _signInState.value = com.echoledger.mobile.core.SignInFlow.State()
                _message.value = "Signed in as $email"
            }

            is ApiClient.CodeResult.NewAccount -> _signInState.update {
                it.copy(step = com.echoledger.mobile.core.SignInFlow.Step.PROFILE, signUpToken = result.next.signUpToken, error = null)
            }
        }
    }

    /** The new account's name, with the Terms accepted and "I am 18 or older" ticked. */
    fun signInCreateAccount(name: String) = viewModelScope.launch {
        val state = _signInState.value
        val token = state.signUpToken ?: return@launch
        val urdu = com.echoledger.mobile.notify.NoticeWords.isUrdu(
            com.echoledger.mobile.notify.AppWords.resources(getApplication())
        )
        val response = signInStep {
            it.authSignUp(token, name.trim(), deviceName(""), BuildConfig.VERSION_NAME, Build.VERSION.RELEASE, installId())
        } ?: return@launch
        // A person who made their account in Urdu goes on in Urdu, on this phone and on the others.
        finishSignIn(signInUrl(), emptyList(), response, state.email, language = if (urdu) "ur" else null)
        _signInState.value = com.echoledger.mobile.core.SignInFlow.State()
        _message.value = "Welcome to EchoLedger"
    }

    /** The browser sign-in being made (since v1.5): its server, PKCE verifier, state and the phone's name. */
    private var browserSignIn: SignIn.Browser? = null

    /** Starts the browser sign-in (Google, passkeys, …); the page sends the phone back to echoledger://signed-in. */
    fun browserSignInUrl(serverUrl: String, typedName: String): String {
        val started = SignIn.Browser.start(SignIn.serverUrl(serverUrl), deviceName(typedName))
        browserSignIn = started
        return started.url()
    }

    /** echoledger://signed-in?code=…&state=… came back: the code becomes this phone's token. */
    fun completeBrowserSignIn(code: String?, state: String?) = viewModelScope.launch {
        val started = browserSignIn
        if (started == null || code.isNullOrBlank() || state != started.state) {
            _message.value = "That sign-in link is not for this sign-in. Start again."
            return@launch
        }
        browserSignIn = null
        _busy.value = true
        try {
            val response = withContext(Dispatchers.IO) {
                ApiClient(started.serverUrl, emptyList(), token = null)
                    .deviceToken(code, started.verifier, started.deviceName, BuildConfig.VERSION_NAME, Build.VERSION.RELEASE, installId())
            }
            finishSignIn(started.serverUrl, emptyList(), response)
            _message.value = "Signed in"
        } catch (e: com.echoledger.mobile.net.ApiException) {
            _message.value = SignIn.message(e.code, e.message)
        } catch (e: Exception) {
            _message.value = com.echoledger.mobile.core.Problems.text(e, "Signing in failed")
        } finally {
            _busy.value = false
        }
    }

    suspend fun account(): com.echoledger.mobile.data.AccountDto? {
        val turn = languageTurn.get()
        val epoch = graph.accountEpoch.get()
        return workspaceCall("The account could not be loaded.") { it.account() }?.also { keepAccount(it, turn, epoch) }
    }

    /**
     * What the phone keeps of the account it read (BE-06): its avatar colour, and its language, spoken while signed in.
     * A read made while a language change is on its way, or begun before the last one ended ([turn] is not the latest),
     * keeps no language: the server may have answered before the change. A read begun for another account ([epoch])
     * keeps nothing. A language the app doesn't speak keeps the last one known. A sign-in without a typed email, or from
     * before the phone kept whose it is, learns here whose account it is, and the recordings that wait for it go on.
     */
    suspend fun keepAccount(account: com.echoledger.mobile.data.AccountDto, turn: Long, epoch: Int) {
        if (!stillAccount(epoch)) return
        var kept: String? = null
        var learned = false
        graph.settings.update {
            if (!stillAccount(epoch)) return@update it
            val whose = com.echoledger.mobile.recording.UnfinishedRecordings.account(it)
                ?.let { known -> if (known.email == null) Owner.of(known.server, account.email) else known }
            learned = whose != it.account
            // Checked with the write: a choice tapped just before it is never overwritten by this older read.
            val settled = languagePatches.get() == 0 && turn == languageTurn.get()
            kept = account.language?.takeIf { l -> l in SPOKEN && settled }
            it.copy(
                account = whose,
                accountLanguage = kept ?: it.accountLanguage,
                avatarColor = account.avatarColor?.takeIf { c -> c in 0..7 } ?: it.avatarColor
            )
        }
        kept?.let { confirmedLanguage = it }
        if (learned) retryPending()
        // The dictated texts of the person before go now, or are the same person's again.
        withContext(Dispatchers.IO) { com.echoledger.mobile.dictation.DictationHistory.of(getApplication()).settle() }
    }

    /**
     * Changes of the account's language: the latest call's number, those on their way (until their answer is applied),
     * a turn that moves with each, and the number of the latest call whose answer the server confirmed.
     */
    private val languageCall = java.util.concurrent.atomic.AtomicLong()
    private val languagePatches = java.util.concurrent.atomic.AtomicInteger()
    private val languageTurn = java.util.concurrent.atomic.AtomicLong()
    private var confirmedCall = 0L

    /** The number of the latest call the server refused: its refusal shows only until an earlier call's answer lands. */
    private var refusedCall = 0L

    /** The changes of the account's language still on their way, their answer not applied yet (for the tests). */
    @androidx.annotation.VisibleForTesting
    internal fun languageChangesInFlight(): Int = languagePatches.get()

    /** The languages the app speaks. */
    private val SPOKEN = setOf("en", "ur")

    /** A turn no language change ever has: an account read with it keeps no language. */
    private val NO_TURN = -1L

    /** The account's language as the server last said it (put back when a change is refused). */
    @Volatile private var confirmedLanguage: String? = null

    /** Settings › Bottom bar (2.0.0-cg): the bar shows [tabs] at once, and the account keeps them for every phone. */
    fun choosePhoneTabs(tabs: List<String>): Job {
        // Numbered here, in the order the person chose, so a later choice wins whichever reaches the store first.
        val ticket = com.echoledger.mobile.ui.v2.shell.BottomBarSync.nextTicket()
        return viewModelScope.launch(Dispatchers.IO) {
            com.echoledger.mobile.ui.v2.shell.BottomBarSync.choose(graph.settings, graph.api(), tabs, ticket)
        }
    }

    /**
     * Settings › Appearance › App language while signed in: the account's language (`PATCH /api/account`), so it
     * changes on every device. Shown at once. Only the latest choice applies its answer; when the server refuses it,
     * the language the server last said comes back, with a message. An earlier choice still on its way may answer after
     * that refusal: once the last of them has, the phone shows what the server confirmed last, so the two agree (P-128).
     * The choice made while signed out is not touched.
     */
    fun setAccountLanguage(language: String) = viewModelScope.launch {
        val call = languageCall.incrementAndGet()
        val epoch = graph.accountEpoch.get()
        val before = graph.settings.current().accountLanguage
        if (confirmedLanguage == null) confirmedLanguage = before
        languagePatches.incrementAndGet()
        languageTurn.incrementAndGet()
        try {
            graph.settings.update { it.copy(accountLanguage = language) }
            val saved = withContext(Dispatchers.IO) { runCatching { graph.api()?.updateLanguage(language) }.getOrNull() }
            if (!stillAccount(epoch)) return@launch
            val now = saved?.let { it.language?.takeIf { l -> l in SPOKEN } ?: language }
            // Any answer the server gave is what it holds now, unless a later call's answer came first: a refusal of
            // the latest call puts back the newest language the server confirmed.
            if (now != null && call > confirmedCall) {
                confirmedCall = call
                confirmedLanguage = now
            }
            if (call != languageCall.get()) {
                // The latest was refused and this was the last change on its way: the server holds what it confirmed last.
                if (refusedCall == languageCall.get() && languagePatches.get() == 1) {
                    graph.settings.update { it.copy(accountLanguage = confirmedLanguage) }
                }
                return@launch
            }
            if (saved != null) {
                graph.settings.update {
                    it.copy(accountLanguage = now, avatarColor = saved.avatarColor?.takeIf { c -> c in 0..7 } ?: it.avatarColor)
                }
            } else {
                refusedCall = call
                graph.settings.update { it.copy(accountLanguage = confirmedLanguage) }
                _message.value = com.echoledger.mobile.notify.AppWords.resources(getApplication())
                    .getString(com.echoledger.mobile.R.string.v2_set_language_not_saved)
            }
        } finally {
            languagePatches.decrementAndGet()
            languageTurn.incrementAndGet()
        }
    }

    /** The account for the Settings card (since v1.7): nothing is said when it can't be read; the card keeps what it had. */
    suspend fun accountQuietly(): com.echoledger.mobile.data.AccountDto? {
        val turn = languageTurn.get()
        val epoch = graph.accountEpoch.get()
        return runCatching { withContext(Dispatchers.IO) { graph.api()?.account() } }.getOrNull()?.also { keepAccount(it, turn, epoch) }
    }

    /** Signs out every device and console session of the account, this phone too (back to the sign-in screen). */
    suspend fun signOutEverywhere(): Boolean {
        val signIn = graph.settings.current().signIns
        workspaceCall("Signing out failed.") { it.signOutEverywhere() } ?: return false
        signOutHere(signIn)
        return true
    }

    /** What a page that asks the server with the sign-in [signIn] does when the answer is that it is over (401). */
    fun signedOutByServer(signIn: Long): () -> Unit = { viewModelScope.launch { signOutHere(signIn) } }

    /** Asks for the account's deletion (7 days to change one's mind); the day it will be deleted, or null. */
    suspend fun deleteAccount(password: String?, otp: String?): String? =
        workspaceCall("The account could not be deleted.") { it.deleteAccount(password, otp) }

    suspend fun exportStatus(id: String): com.echoledger.mobile.data.AccountExportDto? =
        workspaceCall("The export could not be checked.") { it.exportStatus(id) }

    /** Settings → App lock (since v1.6): the widget names recordings by their app only, at once. */
    fun setWidgetHideTitles(hide: Boolean) = viewModelScope.launch {
        graph.settings.update { it.copy(widgetHideTitles = hide) }
        WidgetStateStore.refresh(getApplication())
    }

    /** Sign out: here at once and always. The server hears of it in the background, as soon as it can be reached. */
    fun unpair() = viewModelScope.launch { signOutHere(tellServer = true) }

    private val _syncing = MutableStateFlow(false)

    /** A library sync is running (the first one shows a progress indicator instead of an empty library). */
    val syncing: StateFlow<Boolean> = _syncing.asStateFlow()

    private val _offline = MutableStateFlow(false)

    /** The last sync could not reach the server (C6): the library shows a banner with Retry. */
    val offline: StateFlow<Boolean> = _offline.asStateFlow()

    /** What the phone kept about call pictures (MOM-03) goes for recordings gone from the Library and the phone. */
    private fun pruneCallShots() {
        if (!graph.library.hasSynced()) return
        val items = graph.library.items.value
        val local = runCatching { graph.recordings.all().mapTo(HashSet()) { it.id } }.getOrNull() ?: return
        com.echoledger.mobile.calls.CallShotsStore.prune(
            getApplication(),
            sessions = items.mapTo(HashSet()) { it.id },
            localIds = local + items.mapNotNull { it.clientRef },
            reader = settings.value.reader
        )
    }

    /** Whether this phone has finished at least one library sync since it was paired. */
    fun hasSynced(): Boolean = graph.library.hasSynced()

    /** Settings › Privacy & data: "During calls, keep EchoLedger windows private", for the account (V23-12). */
    fun setPrivateCalls(on: Boolean) {
        viewModelScope.launch(Dispatchers.IO) { com.echoledger.mobile.core.PrivateCallsSync.turn(graph.settings, graph.api(), on) }
    }

    /** Closes the admin's announcement on this phone (since v1.6); a new text shows again. */
    fun closeAnnouncement(key: String) =
        updateSettings { s -> s.copy(closedAnnouncements = (s.closedAnnouncements - key + key).takeLast(20)) }

    /** "Notify me when ready" on a recording page (since v1.6): one notice when its transcript is ready. */
    fun notifyWhenReady(sessionId: String) = com.echoledger.mobile.notify.ReadyWatchWorker.enqueue(getApplication<Application>(), sessionId)

    /** The live status (since 1.3.2): the library again, without the pull-to-refresh spinner or a config fetch. */
    fun refreshQuietly() = viewModelScope.launch(Dispatchers.IO) {
        if (runCatching { graph.library.refresh() }.isSuccess) {
            // The live status asks every 5 s while something moves: the waiting calls at most every 30 s of it.
            val now = android.os.SystemClock.elapsedRealtime()
            if (waitingReadAt.let { it == null || now - it >= WAITING_EVERY_MS }) {
                waitingReadAt = now
                runCatching { graph.library.refreshWaiting() }
            }
            syncViews()
        }
        // Since v1.6: the widget's "Transcribing · part 2 of 3" moves with the app's.
        WidgetStateStore.refresh(getApplication())
    }

    /** The first day (PR-H06) is decided only after the signed-in account's own sync has ended well. */
    private val firstDaySync = com.echoledger.mobile.ui.v2.home.FirstDaySync()
    private val _syncedAccount = MutableStateFlow<String?>(null)

    /** The account (its first-day key) whose list last came in a sync that worked, or null. */
    val syncedAccount: StateFlow<String?> = _syncedAccount.asStateFlow()

    private suspend fun firstDayKey(): String? = graph.settings.current().let {
        com.echoledger.mobile.ui.v2.home.FirstDay.account(it.account?.server ?: it.serverUrl, it.account?.email)
    }

    fun refresh() = viewModelScope.launch {
        // Whose sync this is: a 401 to it says nothing about a sign-in that comes meanwhile.
        val signIn = graph.settings.current().signIns
        firstDaySync.step(true, firstDayKey(), ok = true, hasSynced = false)
        _syncing.value = true
        try {
            withContext(Dispatchers.IO) {
                // The server's contract version decides the v1 or v1.1 flows (open sessions, usage reports).
                try {
                    // Which sign-in the config is read for: a read that lands after another sign-in leaves its pins alone.
                    val readFor = graph.settings.current().let { it.serverUrl to it.signIns }
                    graph.api()?.config()?.let { config ->
                        graph.settings.update {
                            it.copy(
                                serverApiVersion = config.apiVersion,
                                // The server's pins follow on every read: a new set rotates them, an empty list ends
                                // pinning (the API client is built again for the new pins, EchoLedgerApp.api).
                                pins = if ((it.serverUrl to it.signIns) == readFor) {
                                    com.echoledger.mobile.net.Pins.fromServer(it.pins, config.pins)
                                } else {
                                    it.pins
                                },
                                markerTags = config.markers?.tags.orEmpty(),
                                unsureStyle = config.unsure?.style ?: "brackets",
                                unsureThreshold = config.unsure?.threshold ?: 0.5,
                                unsureNote = config.unsure?.note ?: true,
                                liveTranslate = com.echoledger.mobile.translate.ConsoleDefaults.apply(
                                    it.liveTranslate,
                                    config.liveTranslate
                                ),
                                plan = com.echoledger.mobile.core.PlanState.from(config.plan, config.workspace, keep = it.plan),
                                serverNotices = com.echoledger.mobile.core.ServerNotices(
                                    config.appUpdate,
                                    config.announcement,
                                    config.maintenance
                                ),
                                // Since 2.0.0-a/b: the redesign's flags and how long Trash keeps a recording.
                                uiFlags = config.uiFlags,
                                uiClassic = config.uiClassic,
                                uiDesign = config.uiDesign,
                                relayPins = config.relayPins,
                                trashKeepHours = config.trash?.keepHours?.takeIf { hours -> hours > 0 }
                                    ?: com.echoledger.mobile.data.TrashConfig.DEFAULT_HOURS,
                                support = config.support
                            )
                        }
                        // V23-12: the account's "During calls, keep EchoLedger windows private" (ca_privacy_v2).
                        graph.api()?.let { api ->
                            runCatching { com.echoledger.mobile.core.PrivateCallsSync.follow(graph.settings, api, config, readFor.second) }
                            // 2.0.0-cg: the bottom bar's tabs, as the account keeps them (sidebar_custom). On its own: a
                            // choice still on its way over a slow network never holds up the library.
                            viewModelScope.launch(Dispatchers.IO) {
                                runCatching {
                                    com.echoledger.mobile.ui.v2.shell.BottomBarSync.follow(graph.settings, api, config, readFor.second)
                                }
                            }
                        }
                    }
                } catch (e: ApiException) {
                    // No config answer is no reason to skip the library: keep the last known contract version.
                }
                // Since v1.6: what the plan allows (badges, locks, limits); a server older than v1.6 answers 404.
                runCatching { graph.api()?.entitlements() }.getOrNull()?.let { e ->
                    graph.settings.update { it.copy(plan = com.echoledger.mobile.core.PlanState.withEntitlements(it.plan, e)) }
                }
                // The account's language and avatar colour (BE-06): the phone speaks its language while signed in.
                val turn = languageTurn.get()
                val epoch = graph.accountEpoch.get()
                runCatching { graph.api()?.account() }.getOrNull()?.let { keepAccount(it, turn, epoch) }
                graph.library.refresh()
                pruneCallShots()
                // The calls waiting for Keep or Discard on any device, which the sync leaves out (Needs you lists them).
                waitingReadAt = android.os.SystemClock.elapsedRealtime()
                runCatching { graph.library.refreshWaiting() }
                syncViews()
            }
            com.echoledger.mobile.notify.ActivityWorker.schedule(getApplication())
            com.echoledger.mobile.calls.MissedRecordingWorker.schedule(getApplication(), graph.settings.current())
            SelfUpdate.schedule(getApplication())
            val epoch = graph.accountEpoch.get()
            val clients = withContext(Dispatchers.IO) { graph.api()?.clients(archived = true) }
            sameAccount(epoch) { keepClients(clients) }
            WidgetStateStore.refresh(getApplication())
            _offline.value = false
        } catch (e: NotPairedException) {
            // Revoked on the server: back to the pairing screen. Recordings waiting to upload stay on the phone.
            if (signOutHere(signIn)) _message.value = "This phone was signed out on the server. Sign in again."
        } catch (e: Exception) {
            _offline.value = true
            _message.value = "Offline: showing the last synced library"
        } finally {
            firstDaySync.step(false, firstDayKey(), ok = !_offline.value, hasSynced = graph.library.hasSynced())
            _syncedAccount.value = firstDaySync.syncedFor
            _syncing.value = false
        }
        reloadLocal()
    }

    suspend fun transcript(id: String): TranscriptDto? = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.transcript(id) }.getOrNull()
    }

    /**
     * Retry of a failed transcript (since RTX-01 the only caller; Re-transcribe as is an Improve): the page's own steps say
     * it started, so only a request that fails says so here.
     */
    suspend fun retranscribe(sessionId: String, language: String?): Boolean = withContext(Dispatchers.IO) {
        attempt { graph.api()?.retranscribe(sessionId, language) ?: error("This phone is not paired.") }
            .onFailure {
                // Its audio is in the Trash (STO-C): the page says so with Restore audio instead of a message.
                if (com.echoledger.mobile.net.StorageWatch.inTrashAnswer(it)) {
                    com.echoledger.mobile.net.StorageWatch.markAudioInTrash(sessionId)
                } else {
                    _message.value = com.echoledger.mobile.core.Problems.text(it, "The recording could not be re-transcribed.")
                }
            }
            .isSuccess
    }

    /**
     * Improve a transcript (RTX-01): starts it, or answers with the one already running. A refusal or a request that does
     * not arrive is a failure whose error code the page words (never a floating message).
     */
    suspend fun improve(sessionId: String, language: String?, speakers: Int?): Result<com.echoledger.mobile.data.ImproveJobDto> =
        withContext(Dispatchers.IO) { runCatching { graph.api()?.improve(sessionId, language ?: "auto", speakers) ?: error("not paired") } }

    /** The newest Improve of the recording with its estimate; null when it cannot be read now. */
    suspend fun improveStatus(sessionId: String): com.echoledger.mobile.data.ImproveAnswer? =
        withContext(Dispatchers.IO) { runCatching { graph.api()?.improveStatus(sessionId) }.getOrNull() }

    /** Stops the running Improve; the transcript stays as it was. A failure says why (its error code). */
    suspend fun cancelImprove(sessionId: String): Result<com.echoledger.mobile.data.ImproveJobDto?> =
        withContext(Dispatchers.IO) { runCatching { (graph.api() ?: error("not paired")).cancelImprove(sessionId) } }

    /** The transcript's versions, the current one first; null when they cannot be read now. */
    suspend fun transcriptVersions(sessionId: String): List<com.echoledger.mobile.data.TranscriptVersionDto>? =
        withContext(Dispatchers.IO) { runCatching { graph.api()?.transcriptVersions(sessionId) }.getOrNull() }

    /** Makes [transcriptId] the recording's transcript again; a failure says why (`busy` while an Improve runs). */
    suspend fun useTranscriptVersion(sessionId: String, transcriptId: String): Result<Unit> = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.useTranscriptVersion(sessionId, transcriptId) ?: error("not paired") }.map { }
    }

    /** Show as (since v1.2): the Roman Urdu and English views and their state; null when they cannot be read now. */
    suspend fun transcriptViews(transcriptId: String): TranscriptViewsDto? = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.transcriptViews(transcriptId) }.getOrNull()
    }

    private val viewsRechecking = java.util.concurrent.ConcurrentHashMap.newKeySet<String>()

    /**
     * A row still `making` long after its transcript finished: its views are read (when the Library opens, then about
     * 5 and 15 minutes on: [com.echoledger.mobile.ui.v2.library.LibraryModel.VIEWS_RECHECKS]), and the row takes what
     * they say (failed after 20 minutes with nothing done, or ready), since that change does not reach a sync. One read
     * at a time per row.
     */
    fun recheckViews(item: LibraryItem) {
        val id = item.transcript?.finalTranscriptId ?: return
        if (!viewsRechecking.add(item.id)) return
        viewModelScope.launch(Dispatchers.IO) {
            try {
                // Taken before the server is asked: a sign-out meanwhile makes the answer the last person's.
                val gen = graph.library.generation()
                val now = runCatching { graph.api()?.transcriptViews(id) }.getOrNull() ?: return@launch
                val was = item.transcript?.views ?: return@launch
                if (now.status != was.status) {
                    graph.library.setViewsLocally(item.id, was.copy(status = now.status, progress = now.progress), gen)
                }
            } finally {
                viewsRechecking.remove(item.id)
            }
        }
    }

    /** Show as (since v1.2): asks the server to write the views; null with a message when it cannot. */
    suspend fun makeTranscriptViews(transcriptId: String): TranscriptViewsDto? = withContext(Dispatchers.IO) {
        attempt { graph.api()?.makeTranscriptViews(transcriptId) }
            .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The views could not be started.") }.getOrNull()
    }

    /** Temporary signed streaming URL for the session's recording, or null when it is not (yet) playable. */
    suspend fun playbackUrl(sessionId: String): String? = sessionDetail(sessionId)?.playbackUrl

    /** The session detail: the signed playback URL and the bookmarks; null when it cannot be read now. */
    suspend fun sessionDetail(sessionId: String): SessionDetailDto? = readDetail(sessionId).getOrNull()

    /** The same, or what went wrong ([com.echoledger.mobile.core.Problems.recording] has the words). */
    suspend fun readDetail(sessionId: String): Result<SessionDetailDto> = withContext(Dispatchers.IO) {
        attempt { (graph.api() ?: error("Sign in on this phone first.")).sessionDetail(sessionId) }
    }

    /** `GET /api/search`: matches in every transcript; empty when offline or the query is too short. */
    suspend fun search(query: String): List<SearchItemDto> = withContext(Dispatchers.IO) {
        if (query.trim().length < 2) return@withContext emptyList()
        runCatching { graph.api()?.search(query)?.data.orEmpty() }.getOrDefault(emptyList())
    }

    /**
     * Downloads an export into the app's private cache (`exports/`, emptied first) and returns the file, or null
     * with a message when it failed.
     */
    suspend fun export(transcriptId: String, format: String, view: String? = null): File? = withContext(Dispatchers.IO) {
        try {
            val api = graph.api() ?: return@withContext null
            val (bytes, name) = api.export(transcriptId, format, view)
            val dir = File(getApplication<Application>().cacheDir, "exports").apply {
                deleteRecursively()
                mkdirs()
            }
            File(dir, name).apply { writeBytes(bytes) }
        } catch (e: Exception) {
            currentCoroutineContext().ensureActive()
            _message.value = com.echoledger.mobile.core.Problems.text(e, "The export failed.")
            null
        }
    }

    /**
     * Export ▸ For AI, with screens (since 2.1, AIX-01): the transcript with its screens as one ZIP or PDF ([format]
     * `ai_zip` or `ai_pdf`) in the app's private `exports/` cache, to share. [onQueued]: a large recording is being made
     * on the server, which can take a few minutes. The failure is the caller's to say ([aiExportProblem]).
     */
    suspend fun exportForAi(transcriptId: String, format: String, onQueued: () -> Unit = {}): Result<File> = withContext(Dispatchers.IO) {
        runCatching {
            val api = graph.api() ?: throw IllegalStateException(com.echoledger.mobile.core.Problems.SIGN_IN)
            val dir = File(getApplication<Application>().cacheDir, "exports").apply {
                deleteRecursively()
                mkdirs()
            }
            api.exportForAi(transcriptId, format, dir, onQueued = onQueued)
        }.onFailure { if (it is kotlinx.coroutines.CancellationException) throw it }
    }

    /**
     * The recording's voice (since v1.6, Send to WhatsApp) in the app's private `exports/` cache, or in [dir] (Send to
     * WhatsApp's share folder), from its temporary signed address, named after [title] with the extension its type
     * gives (.m4a, .ogg, .mp3, .wav). Null with a message when it could not be fetched, and no half-written file left.
     * Cancelling (the share closed) stops the download at once.
     */
    suspend fun downloadAudio(sessionId: String, title: String, dir: File? = null): File? = withContext(Dispatchers.IO) {
        var file: File? = null
        try {
            val api = graph.api() ?: return@withContext null
            val detail = readDetail(sessionId).getOrElse {
                _message.value = com.echoledger.mobile.core.Problems.recording(it)
                return@withContext null
            }
            // Without an address nothing is fetched: a film somebody sent never comes to this phone.
            val url = detail.playbackUrl ?: run {
                val own = library.value.any { it.id == sessionId }
                _message.value = com.echoledger.mobile.core.Problems.noSound(detail.sound, own)
                return@withContext null
            }
            val folder = (dir ?: File(getApplication<Application>().cacheDir, "exports")).apply { mkdirs() }
            val base = title.replace(Regex("[^\\p{L}\\p{N} ._-]"), "").trim().ifBlank { "Recording" }.take(60)
            val known = url.toHttpUrlOrNull()?.pathSegments?.lastOrNull()?.substringAfterLast('.', "")
            val call = api.http.newCall(okhttp3.Request.Builder().url(url).build())
            suspendCancellableCoroutine { cont ->
                cont.invokeOnCancellation { call.cancel() }
                call.enqueue(object : okhttp3.Callback {
                    override fun onFailure(call: okhttp3.Call, e: java.io.IOException) = cont.resumeWithException(e)

                    override fun onResponse(call: okhttp3.Call, response: okhttp3.Response) {
                        try {
                            response.use { resp ->
                                if (!resp.isSuccessful) throw java.io.IOException("The voice could not be downloaded (${resp.code}).")
                                val ext = com.echoledger.mobile.share.WhatsAppShare.voiceExtension(resp.header("Content-Type"), known)
                                val out = File(folder, "$base.$ext").also { file = it }
                                if (!cont.isActive) return
                                out.outputStream().use { o -> resp.body.byteStream().copyTo(o) }
                            }
                            cont.resume(Unit)
                        } catch (e: Exception) {
                            if (!cont.isActive) file?.delete()
                            cont.resumeWithException(e)
                        }
                    }
                })
            }
            file
        } catch (e: Exception) {
            file?.delete()
            if (e is kotlinx.coroutines.CancellationException) throw e
            _message.value = "The voice could not be downloaded. Check the connection and try again."
            null
        }
    }

    /**
     * Save audio, as on the computer: the recording's voice into Downloads/EchoLedger, named after [title]; true once it
     * is there, else false and the message (the download's own when that failed).
     */
    suspend fun saveAudio(sessionId: String, title: String): Boolean {
        val file = downloadAudio(sessionId, title) ?: return false
        val saved = withContext(Dispatchers.IO) {
            try {
                com.echoledger.mobile.share.AudioDownloads.save(getApplication<Application>().contentResolver, file)
            } finally {
                file.delete()
            }
        }
        if (!saved) _message.value = "The audio could not be saved."
        return saved
    }

    suspend fun createShare(sessionId: String, expiresIn: Long, password: String?, includeAudio: Boolean): ShareLinkDto? =
        withContext(Dispatchers.IO) {
            attempt { graph.api()?.createShare(sessionId, expiresIn, password, includeAudio) }
                .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The link could not be made.") }.getOrNull()
        }

    suspend fun shares(sessionId: String): List<ShareLinkDto> = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.shares(sessionId)?.data.orEmpty() }.getOrDefault(emptyList())
    }

    /** Shared › My links: every link the person made; null when it could not be read (the page offers Retry). */
    suspend fun myLinks(): List<ShareLinkDto>? = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.allShares()?.data }.getOrNull()
    }

    suspend fun revokeShare(id: String): Boolean = withContext(Dispatchers.IO) {
        attempt { graph.api()?.revokeShare(id) }
            .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The link could not be revoked.") }.isSuccess
    }

    /** "Add to vocabulary": for the selected client, or for every recording. */
    fun addKeyterm(term: String, clientId: String?) = viewModelScope.launch(Dispatchers.IO) {
        runCatching { graph.api()?.addKeyterm(term.trim(), clientId) }
            .onSuccess { _message.value = "Added “${term.trim()}” to the vocabulary" }
            .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The term could not be added.") }
    }

    // ---- Organising the library (B15) ------------------------------------------------------------------------------

    /** Pins, moves or relabels one recording; the library syncs afterwards. False (with a message) when it failed. */
    suspend fun organise(
        id: String,
        pinned: Boolean? = null,
        clientId: String? = null,
        clearClient: Boolean = false,
        labels: List<String>? = null,
        keep: Boolean? = null,
        title: String? = null,
        important: Boolean? = null
    ): Boolean {
        val ok = withContext(Dispatchers.IO) {
            attempt {
                graph.api()?.updateSession(id, pinned, clientId, clearClient, labels, keep, title, important)
                    ?: error("Not signed in")
            }
                .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The change could not be saved.") }.isSuccess
        }
        if (ok) refresh()
        return ok
    }

    // ---- Lists (D14, contract 2.0.0-m) --------------------------------------------------------------------------------

    private val _lists = MutableStateFlow<List<com.echoledger.mobile.data.ListDto>>(emptyList())

    /** The person's lists in the chip row's order (empty until read, or offline). */
    val lists: StateFlow<List<com.echoledger.mobile.data.ListDto>> = _lists.asStateFlow()

    /** Reads the lists again (on opening the Library and after each sync). */
    suspend fun loadLists() {
        val epoch = graph.accountEpoch.get()
        withContext(Dispatchers.IO) { runCatching { graph.api()?.lists() }.getOrNull() }?.let { sameAccount(epoch) { _lists.value = it } }
    }

    /** What went wrong with a list's name, in the server's codes: the screen words them. */
    enum class ListProblem { Reserved, Exists, Other }

    private fun listProblem(e: Throwable): ListProblem = when ((e as? com.echoledger.mobile.net.ApiException)?.code) {
        "name_reserved" -> ListProblem.Reserved
        "list_exists" -> ListProblem.Exists
        else -> ListProblem.Other.also { _message.value = com.echoledger.mobile.core.Problems.text(e, "The list could not be saved.") }
    }

    /** `POST /api/lists`: the new list (with [icon] since 2.0.0-ce), or what was wrong with its name. */
    suspend fun createList(name: String, color: String?, icon: String? = null): Result<com.echoledger.mobile.data.ListDto> {
        val epoch = graph.accountEpoch.get()
        return withContext(Dispatchers.IO) {
            runCatching { graph.api()?.createList(name, color, icon) ?: error("Not signed in") }
        }.onSuccess { made ->
            sameAccount(epoch) { _lists.value = (_lists.value.filterNot { it.key == made.key } + made).sortedBy { it.position } }
        }
    }

    fun problemOf(e: Throwable): ListProblem = listProblem(e)

    /** `PATCH /api/lists/{key}`: a new name, colour or icon; the library follows (every recording's label changed). */
    suspend fun updateList(
        key: String,
        name: String? = null,
        color: String? = null,
        icon: com.echoledger.mobile.data.ListIcon? = null
    ): Result<com.echoledger.mobile.data.ListDto> {
        val epoch = graph.accountEpoch.get()
        return withContext(Dispatchers.IO) { runCatching { graph.api()?.updateList(key, name, color, icon) ?: error("Not signed in") } }
            .onSuccess { changed ->
                sameAccount(epoch) {
                    _lists.value = _lists.value.map { if (it.key == key) changed else it }
                    if (name != null) refreshQuietly()
                }
            }
            // Another device may have changed or removed it: read the lists again.
            .onFailure { if (stillAccount(epoch)) loadLists() }
    }

    /** `DELETE /api/lists/{key}`: the list goes, its recordings stay. */
    suspend fun deleteList(key: String): Boolean {
        val epoch = graph.accountEpoch.get()
        return withContext(Dispatchers.IO) {
            attempt { graph.api()?.deleteList(key) ?: error("Not signed in") }
                .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The list could not be deleted.") }.isSuccess
        }.also { ok ->
            if (ok) {
                sameAccount(epoch) {
                    _lists.value = _lists.value.filterNot { it.key == key }
                    refreshQuietly()
                }
            } else if (stillAccount(epoch)) {
                loadLists()
            }
        }
    }

    /**
     * `POST /api/lists/defaults` (labels_v2): Add suggested labels and Restore default labels; the row as it is now, and
     * the keys of the defaults added (none when the person had them all).
     */
    suspend fun addDefaultLabels(): List<String>? {
        val epoch = graph.accountEpoch.get()
        val answer = withContext(Dispatchers.IO) {
            attempt { graph.api()?.addDefaultLists() ?: error("Not signed in") }
                .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The default labels could not be added.") }
                .getOrNull()
        } ?: return null
        sameAccount(epoch) { _lists.value = answer.data }
        return answer.added
    }

    /**
     * `POST /api/lists/{key}/restore` (2.0.0-ce): Undo after Delete, within its minute: the list back in its place and its
     * label on the recordings that lost it.
     */
    suspend fun restoreList(key: String): Boolean {
        val epoch = graph.accountEpoch.get()
        val ok = withContext(Dispatchers.IO) {
            attempt { graph.api()?.restoreList(key) ?: error("Not signed in") }
                .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The label could not be brought back.") }
                .isSuccess
        }
        if (stillAccount(epoch)) {
            // Its place moved the lists after it: read the row again, and the recordings that got the label back.
            loadLists()
            if (ok) refreshQuietly()
        }
        return ok
    }

    /** `PUT /api/lists/order`: [key] one place earlier ([delta] −1) or later (+1). */
    suspend fun moveList(key: String, delta: Int): Boolean {
        val keys = com.echoledger.mobile.core.LibraryLists.moved(_lists.value, key, delta) ?: return false
        val epoch = graph.accountEpoch.get()
        val ordered = withContext(Dispatchers.IO) {
            attempt { graph.api()?.orderLists(keys) ?: error("Not signed in") }
                .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The lists could not be moved.") }.getOrNull()
        } ?: return false.also { if (stillAccount(epoch)) loadLists() }
        sameAccount(epoch) { _lists.value = ordered }
        return true
    }

    /**
     * Puts [ids] in [list] or takes them out (bulk label / unlabel, no toast of its own); the ids that changed, or null
     * when it failed (with a message). Only those come back on Undo.
     */
    suspend fun label(ids: List<String>, list: com.echoledger.mobile.data.ListDto, add: Boolean): List<String>? {
        if (ids.isEmpty()) return emptyList()
        val ok = withContext(Dispatchers.IO) {
            attempt {
                graph.api()?.bulk(ids.take(Organise.MAX_BULK), if (add) "label" else "unlabel", null, list.name)
                    ?: error("Not signed in")
            }
                .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The change could not be saved.") }.isSuccess
        }
        if (!ok) return null
        withContext(Dispatchers.IO) { runCatching { graph.library.refresh() } }
        loadLists()
        return ids.take(Organise.MAX_BULK)
    }

    /** One action for the selected recordings; how many changed, or null (with a message) when it failed. */
    suspend fun bulk(ids: List<String>, action: String, clientId: String? = null, label: String? = null): Int? {
        val changed = withContext(Dispatchers.IO) {
            attempt { graph.api()?.bulk(ids.take(Organise.MAX_BULK), action, clientId, label) ?: error("Not signed in") }
                .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The change could not be saved.") }.getOrNull()
        }
        if (changed != null) {
            _message.value =
                if (action == "delete") {
                    "$changed deleted"
                } else if (changed == 1) {
                    "1 recording updated"
                } else {
                    "$changed recordings updated"
                }
            refresh()
        }
        return changed
    }

    /**
     * What [deleteMany] did: [went] the ids known to be gone (Undo brings back exactly these), [changed] how many the
     * server deleted. When some were refused and the sync after it failed, which ones went is not known: [went] is
     * empty and the screen says "N deleted" without Undo.
     */
    data class Deleted(val went: List<String>, val changed: Int)

    /** What a Transcribe (one recording, or the selection) came to (2.0.0-j); the screen says it in its own words. */
    sealed interface TranscribeOutcome {
        /** Started: [started] ids, [skipped] ones with why, [minutes] of the plan they use. */
        data class Started(val started: List<String>, val skipped: List<com.echoledger.mobile.data.TranscribeSkipped>, val minutes: Long) :
            TranscribeOutcome

        /** The month's minutes can't cover it; nothing started. */
        data class Budget(val needed: Long?, val left: Long?) : TranscribeOutcome

        /** Free without an own key: nothing started. */
        data object NeedsKey : TranscribeOutcome

        /** Already transcribed, or still uploading. */
        data object NotAudioOnly : TranscribeOutcome

        /** Any other refusal, in the server's or the app's words (null: the screen's own "could not be transcribed"). */
        data class Failed(val words: String?) : TranscribeOutcome
    }

    private fun transcribeRefused(e: Throwable): TranscribeOutcome = when ((e as? com.echoledger.mobile.net.ApiException)?.code) {
        "budget_exceeded" -> TranscribeOutcome.Budget(e.minutesNeeded, e.minutesLeft)
        "needs_transcription_key" -> TranscribeOutcome.NeedsKey
        "not_audio_only" -> TranscribeOutcome.NotAudioOnly
        else -> TranscribeOutcome.Failed(com.echoledger.mobile.core.Problems.text(e, "").ifBlank { null })
    }

    /** `POST /api/sessions/transcribe-estimate`: the minutes transcribing [ids] would use, null when it can't be asked. */
    suspend fun transcribeEstimate(ids: List<String>): com.echoledger.mobile.data.TranscribeEstimateAnswer? = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.transcribeEstimate(ids) }.getOrNull()
    }

    /** "Transcribe selected": starts every audio-only one among [ids] (all or nothing for the minutes), then syncs. */
    suspend fun transcribeMany(ids: List<String>): TranscribeOutcome = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.transcribeSessions(ids) ?: error("Not signed in") }.fold(
            onSuccess = {
                refreshQuietly()
                TranscribeOutcome.Started(it.started, it.skipped, it.minutes)
            },
            onFailure = ::transcribeRefused
        )
    }

    /** Transcribe on an audio-only recording: its first transcript starts; the Library takes the answer at once. */
    suspend fun transcribeOne(id: String): TranscribeOutcome = withContext(Dispatchers.IO) {
        // Taken before the server is asked: a sign-out meanwhile makes the answer the last person's.
        val gen = graph.library.generation()
        runCatching { graph.api()?.transcribeSession(id) ?: error("Not signed in") }.fold(
            onSuccess = { answer ->
                graph.library.upsertLocally(answer.session, gen)
                refreshQuietly()
                TranscribeOutcome.Started(listOf(id), emptyList(), answer.session.transcribeEstimate?.minutes ?: 0)
            },
            onFailure = {
                if (com.echoledger.mobile.net.StorageWatch.inTrashAnswer(it)) com.echoledger.mobile.net.StorageWatch.markAudioInTrash(id)
                transcribeRefused(it)
            }
        )
    }

    /**
     * Library v2's Delete (one or many), on classic's path (`POST /api/sessions/bulk` with "delete", at most
     * [Organise.MAX_BULK]): the ids that went, worked out once the library has synced again (an id the server did not
     * change, someone else's or one already gone, is not among them), or null when the server refused. Says nothing on
     * success: the screen shows its own "deleted · Undo".
     */
    suspend fun deleteMany(ids: List<String>): Deleted? {
        val sent = ids.take(Organise.MAX_BULK)
        val changed = withContext(Dispatchers.IO) {
            attempt { graph.api()?.bulk(sent, "delete") ?: error("Not signed in") }
                .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The change could not be saved.") }.getOrNull()
        } ?: return null
        if (changed >= sent.size) {
            refresh().join()
            return Deleted(sent, changed)
        }
        // Some were refused: the library as the server has it now says which went.
        val synced = withContext(Dispatchers.IO) { runCatching { graph.library.refresh() }.isSuccess }
        refresh().join()
        if (!synced) return Deleted(emptyList(), changed)
        val still = library.value.filter { !it.deleted }.mapTo(HashSet()) { it.id }
        return Deleted(sent.filter { it !in still }.take(changed), changed)
    }

    /** Undo of [deleteMany]: restores each of [ids], then syncs once. Returns how many came back; a failure says why. */
    suspend fun restoreMany(ids: List<String>): Int = restoreManyIds(ids).size

    /** [restoreMany], with which of [ids] came back (in their order). */
    suspend fun restoreManyIds(ids: List<String>): List<String> {
        val back = withContext(Dispatchers.IO) {
            val api = graph.api() ?: return@withContext emptyList()
            var failure: Throwable? = null
            val ok = ids.filter { id -> attempt { api.restoreSession(id) }.onFailure { failure = it }.isSuccess }
            failure?.let { _message.value = com.echoledger.mobile.core.Problems.text(it, "The recording could not be restored.") }
            ok
        }
        if (back.isNotEmpty()) refresh().join()
        return back
    }

    /** The finished transcripts of the selected recordings as one zip in the private cache (`exports/`). */
    suspend fun exportSelected(ids: List<String>, format: String): File? = withContext(Dispatchers.IO) {
        try {
            val api = graph.api() ?: return@withContext null
            val (bytes, name) = api.exportSessions(ids.take(Organise.MAX_BULK), format)
            val dir = File(getApplication<Application>().cacheDir, "exports").apply {
                deleteRecursively()
                mkdirs()
            }
            File(dir, name).apply { writeBytes(bytes) }
        } catch (e: Exception) {
            currentCoroutineContext().ensureActive()
            _message.value = com.echoledger.mobile.core.Problems.text(e, "The export failed.")
            null
        }
    }

    /**
     * A new client folder, added to the list right away: the server is asked on IO, and the list changed once back
     * (on the main thread, at once for a caller already there, also one blocking it with runBlocking).
     */
    suspend fun createClient(name: String): ClientDto? {
        val epoch = graph.accountEpoch.get()
        val created = withContext(Dispatchers.IO) {
            attempt { graph.api()?.createClient(name.trim()) }
                .onFailure {
                    _message.value = com.echoledger.mobile.core.Problems.text(it, "The project could not be created.")
                }.getOrNull()
        } ?: return null
        sameAccount(epoch) { _clients.value = _clients.value.filterNot { it.id == created.id } + created }
        return created
    }

    // ---- Projects, filing rules and sharing (since v1.5) -----------------------------------------------------------

    private val _projectsTarget = MutableStateFlow<ProjectsTarget?>(null)

    /** Where the Projects tab should go next (a link opened in the app); the tab clears it once it went there. */
    val projectsTarget: StateFlow<ProjectsTarget?> = _projectsTarget.asStateFlow()

    fun openInProjects(target: ProjectsTarget?) {
        _projectsTarget.value = target
    }

    private suspend fun reloadClients() {
        val epoch = graph.accountEpoch.get()
        withContext(Dispatchers.IO) { runCatching { graph.api()?.clients(archived = true) }.getOrNull() }?.let {
            sameAccount(epoch) { keepClients(it) }
        }
    }

    /**
     * A `GET /api/clients?archived=1` answer (UX-09): the default list, the archived projects apart, and whether this
     * server can archive. An older server sends its usual list without `archived_at`: every project is in the default
     * list and nothing is archived. Main thread only (through [sameAccount]).
     */
    private fun keepClients(answer: com.echoledger.mobile.data.ClientsResponse?) {
        val all = answer?.data.orEmpty()
        _clients.value = all.filter { it.archivedAt == null }
        _archivedClients.value = all.filter { it.archivedAt != null }
        _archiveSupported.value = answer?.archiveKnown == true
    }

    /**
     * Archives a project with every subproject in it, or brings it back with them and any archived project above it
     * (UX-09, 2.0.0-ai); the lists are read again so both are the server's. False, the reason in the message, when it
     * was refused: a viewer, someone else's or a deleted project.
     */
    suspend fun setProjectArchived(id: String, archived: Boolean): Boolean {
        val answer = withContext(Dispatchers.IO) {
            attempt { (graph.api() ?: error(com.echoledger.mobile.core.Problems.SIGN_IN)).setProjectArchived(id, archived) }
                .onFailure {
                    _message.value = com.echoledger.mobile.core.Problems.project(
                        it,
                        if (archived) "The project could not be archived." else "The project could not be unarchived."
                    )
                }.getOrNull()
        } ?: return false
        reloadClients()
        return answer.id == id
    }

    /** The Projects list's sort for the account now (UX-09); before the account is known, for this session only. */
    fun setProjectSort(sort: com.echoledger.mobile.ui.v2.workspace.ProjectSort) {
        if (com.echoledger.mobile.ui.v2.workspace.ProjectList.accountKey(settings.value) == null) {
            _projectSortNow.value = sort
        } else {
            updateSettings { com.echoledger.mobile.ui.v2.workspace.ProjectList.withSort(it, sort) }
        }
    }

    /** A project was opened: first in Recent for the account now (UX-09); before the account is known, this session's. */
    fun noteRecentProject(id: String) {
        if (com.echoledger.mobile.ui.v2.workspace.ProjectList.accountKey(settings.value) == null) {
            _recentProjectsNow.update { com.echoledger.mobile.ui.v2.workspace.ProjectList.noted(it, id) }
        } else {
            updateSettings { com.echoledger.mobile.ui.v2.workspace.ProjectList.withRecent(it, id) }
        }
    }

    /**
     * A project's Members (UX-09): the server's list (since 2.0.0-bp), which counts the sends and open links of the
     * projects it sits in as the web does. An older server answers 404 `not_found`: then its share links (null: a server
     * without a project's links) and the teammates it was sent to, and those the projects it sits in ([within]) were
     * sent to, as a send holds its folders. A server without Sent answers 404: nobody. Null when they couldn't be read.
     */
    suspend fun projectMembers(clientId: String, within: List<ClientDto>): com.echoledger.mobile.ui.v2.workspace.ProjectMembers? =
        withContext(Dispatchers.IO) {
            runCatching {
                val api = graph.api() ?: error(com.echoledger.mobile.core.Problems.SIGN_IN)
                suspend fun <T> orIfMissing(missing: T, read: suspend () -> T): T = try {
                    read()
                } catch (e: ApiException) {
                    if (e.status == 404) missing else throw e
                }
                val members = try {
                    api.projectMembers(clientId)
                } catch (e: ApiException) {
                    // A project that is gone is not an older server.
                    if (e.status != 404 || e.code == "client_not_found") throw e
                    null
                }
                if (members != null) return@runCatching com.echoledger.mobile.ui.v2.workspace.Members.fromServer(members)
                // The links and every Sent read (this project's, then each one it sits in) at once, kept in that order.
                kotlinx.coroutines.coroutineScope {
                    val links = async { orIfMissing(null) { api.projectShares(clientId).data } }
                    val sent = (listOf<ClientDto?>(null) + within).map { from ->
                        async {
                            orIfMissing(emptyList()) { api.sentOf(null, from?.id ?: clientId) }
                                .map { com.echoledger.mobile.ui.v2.workspace.SentMember(it, from) }
                        }
                    }
                    com.echoledger.mobile.ui.v2.workspace.ProjectMembers(links.await(), sent.awaitAll().flatten())
                }
            }.getOrNull()
        }

    /** A new project, inside [parentId] when given; the list is reloaded so the counts and paths are the server's. */
    suspend fun createProject(name: String, parentId: String?, look: com.echoledger.mobile.data.ProjectLookEdit? = null): ClientDto? =
        workspaceCall("The project could not be created.") { it.createProject(name.trim(), parentId, look) }?.also { reloadClients() }

    suspend fun renameProject(id: String, name: String): Boolean = (
        workspaceCall("The project could not be renamed.") {
            it.updateProject(id, name = name.trim())
        } != null
        ).also { if (it) reloadClients() }

    /** Sets a project's icon, colour and description (2.0.0-cd, flag projects_v2); false when it failed (said). */
    suspend fun setProjectLook(id: String, edit: com.echoledger.mobile.data.ProjectLookEdit): Boolean = (
        workspaceCall("The project could not be updated.") { it.setProjectLook(id, edit) } != null
        ).also { if (it) reloadClients() }

    /** Names a recording's speaker ([key]: "Me", "Client", "Speaker 2"); its speakers' names now, null when it failed. */
    suspend fun renameSpeaker(sessionId: String, key: String, name: String): Map<String, String>? = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.renameSpeakers(sessionId, mapOf(key to name.trim())) }.getOrNull()
    }

    /**
     * Names several of a recording's speakers at once (the computer's Speakers dialog): "" takes a name away; with
     * [rememberForProject] they are its project's names for the next recordings. Its names now, null when it failed.
     */
    suspend fun renameSpeakers(sessionId: String, names: Map<String, String>, rememberForProject: Boolean): Map<String, String>? =
        withContext(Dispatchers.IO) {
            runCatching { graph.api()?.renameSpeakers(sessionId, names, rememberForProject) }.getOrNull()
        }

    /**
     * Pins a project to the top of Projects, or unpins it (`PATCH /api/clients/{id}` with `pinned`, the desktop's and the
     * web's Pin; the list's menu and the project's page): the lists are read again so they are the server's. False, the
     * reason in the message (archived, a viewer's role, a project gone), when it was refused.
     */
    suspend fun pinProject(id: String, pinned: Boolean): Boolean {
        val answer = withContext(Dispatchers.IO) {
            attempt { (graph.api() ?: error(com.echoledger.mobile.core.Problems.SIGN_IN)).updateProject(id, pinned = pinned) }
                .onFailure {
                    _message.value = com.echoledger.mobile.core.Problems.project(
                        it,
                        if (pinned) "The project could not be pinned." else "The project could not be unpinned."
                    )
                }.getOrNull()
        } ?: return false
        reloadClients()
        return answer.id == id
    }

    /** Keep this project's recordings forever (STO-A): retention never deletes them; true once the server has it. */
    suspend fun setProjectKeepForever(id: String, on: Boolean): Boolean =
        (workspaceCall("The setting could not be saved.") { it.setProjectKeepForever(id, on) }?.keepForever == on)
            .also { if (it) reloadClients() }

    /** What the server says of what comes into a project by itself; null, and no word, without an answer or from an older server. */
    suspend fun linkYes(clientId: String): LinkYes? = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.projectMembers(clientId) }.getOrNull()?.let { now ->
            val isOpen = now.links.any { it.project == null }
            now.linkYes?.let { LinkYes(yes = it, waits = now.linkWaits, asks = now.linkAsks, isOpen = isOpen) }
        }
    }

    /** The yes to it, or the yes taken back; true once the server has it, also when the page it was said on is gone by then. */
    suspend fun sayLinkYes(id: String, yes: Boolean): Boolean = viewModelScope.async {
        (workspaceCall("The setting could not be saved.") { it.setProjectLinkYes(id, yes) }?.linkYes == yes)
            .also { if (it) reloadClients() }
    }.await()

    /** Moves a project into [parentId], or to the top level when it is null. */
    suspend fun moveProject(id: String, parentId: String?): Boolean =
        (workspaceCall("The project could not be moved.") { it.updateProject(id, parentId = parentId, toTop = parentId == null) } != null)
            .also { if (it) reloadClients() }

    /** Deletes a project: its recordings go to No project and its subfolders up a level (said in the message). */
    suspend fun deleteProject(id: String): Boolean {
        val answer = workspaceCall("The project could not be deleted.") { it.deleteProject(id) } ?: return false
        // Chosen for new recordings: the next one goes into no project.
        graph.settings.update { if (it.clientId == id) it.copy(clientId = null) else it }
        _message.value = buildString {
            append("Project deleted")
            if (answer.movedSessions > 0) append(" · ${countLabel(answer.movedSessions)} moved to No project")
        }
        reloadClients()
        refresh()
        return true
    }

    suspend fun filingRules(clientId: String): List<com.echoledger.mobile.data.FilingRuleDto> =
        workspaceCall("The filing rules could not be loaded.") { it.filingRules(clientId) }.orEmpty()

    /**
     * The project's filing rules for a recording's Details ("Filed by"), with no message when they can't be read (a
     * teammate's project, offline): null then, and Details says only that a rule filed it.
     */
    suspend fun filingRulesQuietly(clientId: String): List<com.echoledger.mobile.data.FilingRuleDto>? =
        withContext(Dispatchers.IO) { runCatching { graph.api()?.filingRules(clientId) }.getOrNull() }

    suspend fun addFilingRule(clientId: String, kind: String, value: String): com.echoledger.mobile.data.FilingRuleDto? =
        workspaceCall("The rule could not be added.") { it.addFilingRule(clientId, kind, value.trim()) }

    suspend fun deleteFilingRule(clientId: String, ruleId: Long): Boolean =
        workspaceCall("The rule could not be removed.") { it.deleteFilingRule(clientId, ruleId) } != null

    suspend fun createShareLink(
        sessionId: String?,
        clientId: String?,
        audience: String,
        password: String?,
        people: List<String>,
        allowDownload: Boolean,
        expiresAt: String?
    ): ShareLinkDto? = workspaceCall("The link could not be made.") {
        it.createShareLink(sessionId, clientId, audience, password, people, allowDownload, expiresAt)
    }

    suspend fun projectShares(clientId: String): List<ShareLinkDto> =
        workspaceCall("The links could not be loaded.") { it.projectShares(clientId).data }.orEmpty()

    /** Sends a recording or a project to teammates; true when it went (the message says to how many). */
    suspend fun sendToTeammates(sessionId: String?, clientId: String?, to: List<String>, note: String?): Boolean {
        val sent = workspaceCall("It could not be sent.") { it.sendToTeammates(sessionId, clientId, to, note) } ?: return false
        _message.value = if (sent == 1) "Sent to 1 person" else "Sent to $sent people"
        return true
    }

    /** What you sent of this recording or project; empty on a server older than this list. */
    suspend fun sentOf(sessionId: String?, clientId: String?): List<com.echoledger.mobile.data.SentItemDto> =
        withContext(Dispatchers.IO) { runCatching { graph.api()?.sentOf(sessionId, clientId) }.getOrNull().orEmpty() }

    suspend fun stopSharing(id: String): Boolean {
        workspaceCall("It could not be stopped.") { it.stopSharing(id) } ?: return false
        _message.value = "Stopped sharing"
        return true
    }

    suspend fun sharedWithMe(): List<com.echoledger.mobile.data.SharedItemDto>? =
        workspaceCall("Shared with me could not be loaded.") { it.sharedWithMe() }

    /**
     * "Save to my library": a copy that is yours; the library is synced so it shows at once. What of a project is not in it is
     * said in the same line.
     */
    suspend fun saveShared(id: String): Boolean {
        val saved = workspaceCall("It could not be saved.") { it.saveShared(id) } ?: return false
        say(
            if (saved.leftOut > 0) {
                "Saved to your library · ${saved.leftOut} without a transcript left out"
            } else {
                "Saved to your library"
            },
            com.echoledger.mobile.core.NoticeTarget.Library
        )
        refresh()
        return true
    }

    suspend fun removeShared(id: String): Boolean = workspaceCall("It could not be removed.") { it.removeShared(id) } != null

    suspend fun requestLinks(): List<com.echoledger.mobile.data.RequestLinkDto>? =
        workspaceCall("The request links could not be loaded.") { it.requestLinks() }

    suspend fun createRequestLink(
        title: String,
        clientId: String?,
        expiresAt: String?,
        settings: com.echoledger.mobile.data.RequestSettings? = null
    ): com.echoledger.mobile.data.RequestLinkDto? =
        workspaceCall("The request link could not be made.") { it.createRequestLink(title.trim(), clientId, expiresAt, settings) }

    suspend fun updateRequestLink(
        id: String,
        settings: com.echoledger.mobile.data.RequestSettings
    ): com.echoledger.mobile.data.RequestLinkDto? = workspaceCall("The settings could not be saved.") { it.updateRequestLink(id, settings) }

    // ---- Request submissions (2.0.0-cc, flag request_messages) ----

    suspend fun submissions(clientId: String?, cursor: String? = null): com.echoledger.mobile.data.SubmissionsPage? =
        workspaceCall("The submissions could not be loaded.") { it.submissions(clientId, cursor) }

    /** A project's newest submissions, read quietly for its page's Submissions button; null offline or on an error. */
    suspend fun projectSubmissions(clientId: String): com.echoledger.mobile.data.SubmissionsPage? = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.submissions(clientId, null) }.getOrNull()
    }

    suspend fun submission(id: String): com.echoledger.mobile.data.SubmissionDto? =
        workspaceCall("The submission could not be loaded.") { it.submission(id) }

    suspend fun moveSubmission(id: String, clientId: String?, partIds: List<String>? = null): com.echoledger.mobile.data.SubmissionDto? =
        workspaceCall("The submission could not be moved.") { it.moveSubmission(id, clientId, partIds) }

    suspend fun removeSubmissionPart(id: String, part: String): com.echoledger.mobile.data.SubmissionDto? =
        workspaceCall("It could not be moved to Trash.") { it.removeSubmissionPart(id, part) }

    suspend fun restoreSubmissionPart(id: String, part: String): com.echoledger.mobile.data.SubmissionDto? =
        workspaceCall("It could not be brought back.") { it.restoreSubmissionPart(id, part) }

    suspend fun deleteSubmission(id: String): Boolean =
        workspaceCall("The submission could not be deleted.") { it.deleteSubmission(id) } != null

    /**
     * The submission as one ZIP in the cache (the message and the originals), to share: the only file in the private
     * cache's exports folder, streamed there from the server; null when it failed (said).
     */
    suspend fun submissionZip(id: String): File? = workspaceCall("The ZIP could not be made.") { api ->
        api.submissionZip(id, freshExports())
    }

    /** The private cache's exports folder, emptied: only the newest file shared from there stays. */
    private fun freshExports(): File = File(getApplication<Application>().cacheDir, "exports").apply {
        deleteRecursively()
        mkdirs()
    }

    suspend fun revokeRequestLink(id: String): Boolean =
        workspaceCall("The request link could not be turned off.") { it.revokeRequestLink(id) } != null

    /** A smart folder from the server (`imported`, `shared`); null when it could not be loaded. */
    suspend fun libraryFolder(folder: String): List<LibraryItem>? = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.libraryFolder(folder)?.data }.getOrNull()
    }

    /** The smart folders' counts on the server (since v1.5); null offline or from an older server. */
    suspend fun folderCounts(): Map<String, Int>? = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.libraryFolderCounts() }.getOrNull()
    }

    /** A project's screens (since v1.5), one page; null when they could not be loaded. */
    suspend fun projectScreens(
        clientId: String,
        includeSubfolders: Boolean,
        cursor: String?
    ): com.echoledger.mobile.data.ProjectScreensResponse? =
        withContext(Dispatchers.IO) { runCatching { graph.api()?.projectScreens(clientId, includeSubfolders, cursor) }.getOrNull() }

    /** A recording's screen moments (since v1.5); empty when there are none or they could not be loaded. */
    suspend fun screens(sessionId: String): List<com.echoledger.mobile.data.ScreenDto> = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.screens(sessionId) }.getOrNull().orEmpty()
    }

    /** Deletes one screen moment of a recording (the recording and its transcript stay); false, and the message, if not. */
    suspend fun deleteScreen(sessionId: String, screenId: String): Boolean =
        workspaceCall("The screen could not be deleted.") { it.deleteScreen(sessionId, screenId) } != null

    /**
     * A screen's picture from its signed link; null when it could not be loaded. A link that ran out (403) is asked for
     * again once with [fresh], and the picture loaded from the new one.
     */
    suspend fun screenImage(url: String, fresh: (suspend () -> String?)? = null): androidx.compose.ui.graphics.ImageBitmap? {
        val api = withContext(Dispatchers.IO) { graph.api() } ?: return null
        val first = runCatching { api.screenImage(url) }
        // The new link is asked for on the caller's thread: the page keeps its screens in Compose state.
        val ranOut = fresh != null && (first.exceptionOrNull() as? ApiException)?.status == 403
        val bytes = if (ranOut) fresh?.invoke()?.let { runCatching { api.screenImage(it) }.getOrNull() } else first.getOrNull()
        return bytes?.let { withContext(Dispatchers.IO) { ScreenImages.decode(it) } }
    }

    /** The meeting pack (since v1.5): transcript with its screens, as a PDF or a ZIP in the private cache. */
    suspend fun meetingPack(sessionId: String, format: String, view: String?): File? = withContext(Dispatchers.IO) {
        try {
            val api = graph.api() ?: return@withContext null
            val (bytes, name) = api.meetingPack(sessionId, format, view)
            val dir = File(getApplication<Application>().cacheDir, "exports").apply {
                deleteRecursively()
                mkdirs()
            }
            File(dir, name).apply { writeBytes(bytes) }
        } catch (e: Exception) {
            currentCoroutineContext().ensureActive()
            _message.value = com.echoledger.mobile.core.Problems.text(e, "The meeting pack could not be made.")
            null
        }
    }

    /** What a link opened in the app is for this phone; null = open the web page. */
    suspend fun resolveLink(link: String): com.echoledger.mobile.data.ResolvedLinkDto? = withContext(Dispatchers.IO) {
        graph.api()?.resolveLink(link)
    }
    // ---- Client workspaces (since 1.4) -----------------------------------------------------------------------------

    /**
     * [runCatching] for a request a screen waits for. A person who leaves the screen stops it: that is no failure, so the
     * stop goes on and no message says that something could not be loaded or saved (BW-111).
     */
    private suspend inline fun <T> attempt(block: () -> T): Result<T> =
        runCatching(block).onFailure { currentCoroutineContext().ensureActive() }

    /** Runs one workspace request; null (and the server's words as the message) when it failed. */
    private suspend fun <T> workspaceCall(failed: String, block: suspend (com.echoledger.mobile.net.ApiClient) -> T): T? =
        withContext(Dispatchers.IO) {
            attempt { block(graph.api() ?: error("Sign in on this phone first.")) }
                // By its code, else the server's words unless they name an engine or an AI vendor (P-001): then [failed].
                .onFailure { _message.value = workspaceProblem(it, failed) }.getOrNull()
        }

    /** Whether the server has AI set up, as a project's workspace says; null when that could not be read (said nowhere). */
    suspend fun aiConfigured(clientId: String): Boolean? = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.workspace(clientId)?.ai?.configured }.getOrNull()
    }

    suspend fun workspace(clientId: String) = workspaceCall("The project's workspace could not be loaded.") { it.workspace(clientId) }

    /**
     * A project's Overview (projects_v2), or null when it cannot be read: the page then shows the newest items and the
     * Ask box, as while its AI is off, and says nothing (a project sent by a teammate has no Overview: 404).
     */
    suspend fun projectOverview(clientId: String): com.echoledger.mobile.data.ProjectOverviewDto? = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.projectOverview(clientId) }.getOrNull()
    }

    suspend fun setAiNotes(clientId: String, on: Boolean) = workspaceCall("The setting could not be saved.") {
        it.setClientAiNotes(clientId, on)
    }

    suspend fun saveBrief(clientId: String, sections: com.echoledger.mobile.data.BriefSections) =
        workspaceCall("The brief could not be saved.") { it.updateBrief(clientId, sections) }

    suspend fun refreshBrief(clientId: String) = workspaceCall("The brief could not be made again.") { it.refreshBrief(clientId) }

    suspend fun addMemory(clientId: String, kind: String, text: String) =
        workspaceCall("The line could not be added.") { it.addMemory(clientId, kind, text) }

    suspend fun updateMemory(clientId: String, item: String, text: String? = null, pinned: Boolean? = null) =
        workspaceCall("The line could not be saved.") { it.updateMemory(clientId, item, text, pinned) }

    suspend fun deleteMemory(clientId: String, item: String) = workspaceCall("The line could not be removed.") {
        it.deleteMemory(clientId, item)
    }

    /** Uploads picked files to a client's workspace; how many went up. */
    suspend fun addClientFiles(clientId: String, uris: List<android.net.Uri>): Int = workspaceCall("The files could not be added.") { api ->
        val context = getApplication<android.app.Application>()
        uris.count { uri ->
            val picked = com.echoledger.mobile.share.FileImport.describe(context, uri)
            val bytes = context.contentResolver.openInputStream(uri)?.use { it.readBytes() } ?: return@count false
            attempt { api.uploadClientFile(clientId, picked.name, ClientFiles.mime(picked.mime, picked.name), bytes) }
                .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The files could not be added.") }.isSuccess
        }
    } ?: 0

    suspend fun addInstructions(clientId: String, name: String, text: String) =
        workspaceCall("The instructions could not be saved.") { it.addInstructions(clientId, name, text) }

    suspend fun deleteClientFile(clientId: String, file: String) = workspaceCall("The file could not be removed.") {
        it.deleteClientFile(clientId, file)
    }

    suspend fun ask(clientId: String, question: String, language: String) =
        workspaceCall("The AI assistant could not answer right now. Try again in a minute.") { it.ask(clientId, question, language) }

    /**
     * Ask for the v2 screen (P-089): the answer, or the failure itself (offline or not, the server's status and code,
     * and words for people), never null plus a message elsewhere. The classic screen keeps [ask].
     */
    suspend fun askOutcome(clientId: String, question: String, language: String): AskOutcome =
        askOutcome(AskScope.Project(clientId), question, language)

    /** Ask a project, one recording or all of the person's recordings (since 2.0.0-o); the same outcomes. */
    suspend fun askOutcome(scope: AskScope, question: String, language: String): AskOutcome = withContext(Dispatchers.IO) {
        try {
            val api = graph.api() ?: error(com.echoledger.mobile.core.Problems.SIGN_IN)
            AskOutcome.Answer(
                when (scope) {
                    is AskScope.Project -> api.ask(scope.id, question, language)
                    is AskScope.Recording -> api.askRecording(scope.id, question, language)
                    AskScope.Everywhere -> api.askEverywhere(question, language)
                }
            )
        } catch (e: kotlinx.coroutines.CancellationException) {
            throw e
        } catch (e: Exception) {
            askFailure(e)
        }
    }

    /** A thumbs up or down, or a report, on an AI answer, and how it went (the screen says so). */
    suspend fun sendAiFeedback(report: com.echoledger.mobile.core.AiFeedback.Report): com.echoledger.mobile.core.AiFeedback.Outcome =
        withContext(Dispatchers.IO) {
            val api = graph.api() ?: return@withContext com.echoledger.mobile.core.AiFeedback.Outcome.Failed
            com.echoledger.mobile.core.AiFeedback.attempt { api.sendAiFeedback(report) }
        }

    /** The plain words for a refused workspace call, by its code (never the server's text about its AI provider). */
    internal fun workspaceProblem(e: Throwable, failed: String): String = when ((e as? ApiException)?.code) {
        "ai_unavailable" -> AI_NOT_SET_UP

        // Making or moving a project into an archived one (UX-09, 2.0.0-ai).
        "project_archived" -> com.echoledger.mobile.core.Problems.PROJECT_ARCHIVED

        // An edited line met newer words, and the answer did not bring them (the page shows them otherwise).
        in com.echoledger.mobile.core.Problems.NEWER_TEXT -> failed

        // The server's own words; a connection's or a library's never reach the screen (P-024).
        else -> if (e is ApiException) {
            com.echoledger.mobile.core.VendorNames.plain(e.message, failed)
        } else {
            com.echoledger.mobile.core.Problems.text(e, failed)
        }
    }

    suspend fun bundle(clientId: String) = workspaceCall("The text could not be made.") { it.bundle(clientId) }

    /** The words typed in transcripts' lines that are not saved yet, of every recording. */
    val unsavedLines = graph.unsavedLines

    /**
     * What became of [line], for the page of its recording: its words are [saved], or they wait. [now]: the transcript as it is
     * by now; null when it could not be read.
     */
    class LineCame(val line: com.echoledger.mobile.core.UnsavedLine, val saved: Boolean, val now: TranscriptDto?)

    private val _lineCame = MutableSharedFlow<LineCame>(extraBufferCapacity = 16)
    val lineCame: SharedFlow<LineCame> = _lineCame.asSharedFlow()

    /** One edited line after the other: each answer brings the whole transcript, and an older one would take newer words back. */
    private val lineTurn = Mutex()

    /**
     * Sends the words of [line] in the place of those that stand in it. It goes on when the sheet or the page closes. Words that
     * were not saved wait ([unsavedLines]), and when their line is not on the screen any more the phone names the recording.
     */
    fun saveLine(line: com.echoledger.mobile.core.UnsavedLine) = viewModelScope.launch {
        var sent = false
        try {
            lineTurn.withLock {
                sent = true
                sendLine(line)
            }
        } finally {
            // The app's screen is gone for good: what was on its way waits like the rest, and nobody heard whether it arrived.
            if (!isActive) graph.unsavedLines.waits(line.id, null, failed = true, unsure = sent)
        }
    }

    /** How long the transcript is waited for after a line whose answer did not come (tests shorten it). */
    internal var lineReadMs = LINE_READ_MS

    private suspend fun sendLine(line: com.echoledger.mobile.core.UnsavedLine) {
        val kept = graph.unsavedLines
        // Signed out before its turn came: nobody sends it any more.
        if (kept[line.id] == null) return
        val at = line.line
        val answer = withContext(Dispatchers.IO) {
            attempt {
                val api = graph.api() ?: error("Sign in on this phone first.")
                api.editLine(at.transcriptId, at.index, line.text, was = at.segment.text)
            }
        }
        val now = when (val came = answer.getOrNull()) {
            is ApiClient.EditedLine.Saved -> came.transcript

            is ApiClient.EditedLine.Newer -> came.now

            // Perhaps only the answer got lost: the page must not go on showing the old words as the saved ones. The sheet and the
            // next line wait for this, so the request itself has a limit: one that was sent can't be given up in any other way.
            null -> withContext(Dispatchers.IO) { attempt { graph.api()?.transcript(at.transcriptId, lineReadMs) }.getOrNull() }
        }
        val stands = now?.let(at::on)?.segment?.text
        val saved = answer.getOrNull() is ApiClient.EditedLine.Saved ||
            (stands != null && com.echoledger.mobile.core.UnsavedLines.same(stands, line.text))
        // Neither an answer nor the transcript: nobody can say that the words are not saved.
        val unsure = now == null && com.echoledger.mobile.core.Problems.mayBeDone(answer.exceptionOrNull())
        val theirs = if (saved) kept.drop(line.id) else kept.waits(line.id, now, failed = answer.isFailure, unsure = unsure)
        // Signed out meanwhile: nobody is there to hear of them.
        if (!theirs) return
        val onScreen = kept.shown != null && (kept.shown == at.transcriptId || kept.shown == now?.id)
        if (!saved && !onScreen) {
            say(
                if (unsure) {
                    "Your changes to ${line.title} may not be saved. Open the recording to check."
                } else {
                    "Your changes to ${line.title} weren't saved. Open the recording to save them."
                },
                com.echoledger.mobile.core.NoticeTarget.Recording(line.recording)
            )
        } else if (!saved) {
            answer.exceptionOrNull()?.let {
                _message.value = workspaceProblem(it, if (unsure) "What you typed may not be saved." else "The line could not be saved.")
            }
        }
        _lineCame.emit(LineCame(line, saved, now))
        if (now != null && now.id != at.transcriptId) refreshQuietly()
    }

    /** "Always write X as Y" for the project; null, the reason in the message, when it was refused. */
    suspend fun addReplacement(from: String, to: String, clientId: String?) =
        workspaceCall("The rule could not be added.") { it.addReplacement(from, to, clientId) }

    /** A word for the vocabulary, the project's or the account's; false, the reason in the message, when it was refused. */
    suspend fun addToVocabulary(term: String, clientId: String?): Boolean =
        workspaceCall("The term could not be added.") { it.addKeyterm(term, clientId) } != null

    /**
     * Accepts or dismisses a suggested fix. When the recording has another version by now ([ApiClient.EditedLine.Newer]) nothing
     * was changed: the fix was one of the version before, and that is said. Null: it did not go through, and why is said.
     * Where nothing was taken the Library is read again: the version on the page may be deleted by now, and then no other is sent.
     */
    suspend fun decideSuggestion(transcriptId: String, id: Int, accept: Boolean): ApiClient.EditedLine? {
        val came = workspaceCall("The suggestion could not be saved.") { it.decideSuggestion(transcriptId, id, accept) }
        if (came is ApiClient.EditedLine.Newer) _message.value = "That suggestion is no longer open."
        if (came !is ApiClient.EditedLine.Saved) refreshQuietly()
        return came
    }

    suspend fun sessionNotes(sessionId: String) = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.sessionNotes(sessionId) }.getOrNull()
    }

    suspend fun makeNotes(sessionId: String, language: String) = workspaceCall("The notes could not be started.") {
        it.makeNotes(sessionId, language)
    }

    // ---- Activity centre (B18) -------------------------------------------------------------------------------------

    /** Opening a recording (since v1.3): the dot goes away here at once, and the server is told. */
    fun markOpened(item: LibraryItem) {
        // Since v1.6: every opening counts for Sort by Recently opened (this phone only).
        val at = System.currentTimeMillis()
        updateSettings { s ->
            s.copy(
                libraryOpened = (s.libraryOpened - item.id + (item.id to at)).entries.sortedBy {
                    it.value
                }.takeLast(OPENED_KEEP).associate {
                    it.key to
                        it.value
                }
            )
        }
        if (item.opened != false) return
        val gen = graph.library.generation()
        val turn = OpenedTurn(listOf(item.id))
        viewModelScope.launch(Dispatchers.IO) {
            try {
                graph.library.markOpenedLocally(item.id, gen, turn.change)
                turn.waitForEarlier()
                val told = runCatching { (graph.api() ?: throw NotPairedException()).markOpened(item.id) }.isSuccess
                // The server has it read now: a change after this that it refuses goes back to read.
                if (told) graph.library.confirmOpenedLocally(listOf(item.id), true, gen, turn.change)
            } finally {
                turn.done()
            }
        }
    }

    /**
     * The last read or unread request for each recording that is still on its way (opening it, Mark as read or unread,
     * or a run for many): the next one for the same recording waits for it, so the server gets them in the order they
     * were made. Opening a recording and quickly marking it unread leaves it unread there too.
     */
    private val openedRequests = java.util.concurrent.ConcurrentHashMap<String, Job>()

    /**
     * A place in that line for [ids], taken when the change is made, before anything waits, with the change's number
     * ([change]). Both are taken under one lock, so a later number is always later in line, whichever thread makes it.
     */
    private inner class OpenedTurn(ids: Collection<String>) {
        private val mine: Map<String, CompletableJob> = ids.associateWith { Job() }
        private val earlier = HashMap<String, Job>()
        val change: Long = synchronized(openedRequests) {
            mine.forEach { (id, job) -> openedRequests.put(id, job)?.let { earlier[id] = it } }
            graph.library.nextOpenedChange()
        }

        /** Waits until the requests made before this one for [ids] are answered. */
        suspend fun waitForEarlier(ids: Collection<String> = mine.keys) = ids.mapNotNull { earlier[it] }.joinAll()

        /** This one's requests for [ids] are answered (or won't be sent): the next ones for them may go. */
        fun done(ids: Collection<String> = mine.keys) = ids.forEach { id ->
            mine[id]?.let {
                it.complete()
                openedRequests.remove(id, it)
            }
        }
    }

    /** A sync of its own, so a result (and its words) doesn't wait for it: gone recordings leave the list when it ends. */
    private fun syncSoon() {
        viewModelScope.launch(Dispatchers.IO) { runCatching { graph.library.refresh() } }
    }

    /**
     * Mark as read or Mark as unread for one recording (its menu, contract 2.0.0-t): the dot goes or comes back here at
     * once, and the server is told. Unlike opening it, this is not an opening for Sort by Recently opened. When the
     * server doesn't take it (no connection, a refusal, an older server's 405) the row goes back to what the server has
     * and the failure is the result, for its words; a recording gone from the server brings a sync. It runs in the view
     * model's scope, so leaving the page doesn't cut it short.
     */
    suspend fun markReadAs(item: LibraryItem, read: Boolean): Result<Unit> {
        if ((item.opened != false) == read) return Result.success(Unit)
        val gen = graph.library.generation()
        val turn = OpenedTurn(listOf(item.id))
        return viewModelScope.async(Dispatchers.IO) {
            // All of it inside: whatever happens, even the local write failing, the next change to it may go.
            try {
                graph.library.setOpenedLocally(listOf(item.id), read, gen, turn.change)
                turn.waitForEarlier()
                val failure = try {
                    val api = graph.api() ?: throw NotPairedException()
                    if (read) api.markOpened(item.id) else api.markUnopened(item.id)
                    null
                } catch (e: ApiException) {
                    e
                } catch (e: IOException) {
                    // No connection, or not signed in any more (a NotPairedException is one too).
                    e
                }
                if (failure == null) {
                    graph.library.confirmOpenedLocally(listOf(item.id), read, gen, turn.change)
                    return@async Result.success(Unit)
                }
                // Back to what the server has, unless a newer change came to it meanwhile.
                graph.library.undoOpenedLocally(item.id, turn.change, gen)
                if ((failure as? ApiException)?.status == 404) syncSoon()
                Result.failure(failure)
            } finally {
                turn.done()
            }
        }.await()
    }

    /**
     * What marking many read or unread did (contract 2.0.0-y). [done] changed, here and on the server; [notFound] are gone
     * from the server (a sync follows, and they leave the list); [left] were not done: the run stopped ([failure]: a
     * refusal or no connection), or it reached [Organise.MAX_BULK] one at a time on an older server ([capped]).
     */
    data class OpenedRun(val done: Set<String>, val notFound: Set<String>, val left: List<String>, val failure: Throwable? = null) {
        val total: Int get() = done.size + notFound.size + left.size
        val capped: Boolean get() = left.isNotEmpty() && failure == null
    }

    /**
     * Marks [ids] read ([opened]) or unread (contract 2.0.0-y), on the server and here: one request per [Organise.MAX_BULK].
     * Only a server without the route (405, 404, 403 for the DELETE, or a 2xx with no `done`) is asked one recording at a
     * time, and at most [Organise.MAX_BULK] of them in the whole run (the device's request limit); a server error, 429 or
     * no connection stops the run instead, keeping what was done. Only the ones the server did change here; gone ones
     * bring a sync. It runs in the view model's scope: leaving or turning the screen doesn't cut a run short, and what
     * it did still changes here.
     */
    suspend fun setOpened(ids: List<String>, opened: Boolean): OpenedRun {
        val all = ids.distinct()
        val turn = OpenedTurn(all)
        return viewModelScope.async(Dispatchers.IO) {
            try {
                runOpened(all, opened, turn)
            } finally {
                turn.done()
            }
        }.await()
    }

    /** [setOpened]'s run: each part waits for the requests made before it for the same recordings. */
    private suspend fun runOpened(all: List<String>, opened: Boolean, turn: OpenedTurn): OpenedRun {
        val api = graph.api() ?: return OpenedRun(emptySet(), emptySet(), all, NotPairedException())
        val gen = graph.library.generation()
        val done = LinkedHashSet<String>()
        val gone = LinkedHashSet<String>()
        // Done one at a time and not yet counted as the server's: counted before their part lets a later change go.
        val unconfirmed = LinkedHashSet<String>()
        var oneByOne = false
        var asked = 0
        var failure: Throwable? = null
        fun olderServer(status: Int) = status == 405 || status == 404 || (!opened && status == 403)
        run@ for (chunk in all.chunked(Organise.MAX_BULK)) {
            turn.waitForEarlier(chunk)
            if (!oneByOne) {
                val answer = try {
                    if (opened) api.markOpenedMany(chunk) else api.markUnopenedMany(chunk)
                } catch (e: ApiException) {
                    if (!olderServer(e.status)) {
                        failure = e
                        break@run
                    }
                    null
                } catch (e: IOException) {
                    failure = e
                    break@run
                }
                val did = answer?.done?.filter { it in chunk }
                if (did != null) {
                    done += did
                    gone += answer.notFound.filter { it in chunk }
                    // Only the asked ones change here, whatever else the server's list holds.
                    graph.library.confirmOpenedLocally(did, opened, gen, turn.change)
                    turn.done(chunk)
                    continue@run
                }
                oneByOne = true
            }
            for (id in chunk) {
                if (asked >= Organise.MAX_BULK) break@run
                asked++
                try {
                    if (opened) api.markOpened(id) else api.markUnopened(id)
                    done += id
                    unconfirmed += id
                } catch (e: ApiException) {
                    if (e.status != 404) {
                        failure = e
                        break@run
                    }
                    gone += id
                } catch (e: IOException) {
                    failure = e
                    break@run
                }
            }
            if (unconfirmed.isNotEmpty()) graph.library.confirmOpenedLocally(unconfirmed, opened, gen, turn.change)
            unconfirmed.clear()
            turn.done(chunk)
        }
        // A run that stopped partway: its last part, still held in line, did these.
        if (unconfirmed.isNotEmpty()) graph.library.confirmOpenedLocally(unconfirmed, opened, gen, turn.change)
        if (gone.isNotEmpty()) syncSoon()
        return OpenedRun(done, gone, all.filter { it !in done && it !in gone }, failure)
    }

    /**
     * Looks for missed recordings now (since v1.8; the app opened, at most every 10 minutes and only where something can
     * be missed): new ones join Activity at once, and their reports go out when online.
     */
    fun detectMissed() = viewModelScope.launch(Dispatchers.IO) {
        val app = getApplication<EchoLedgerApp>()
        // The items kept so far show at once, whether or not it looks again now (the store reads its file on first use).
        val store = com.echoledger.mobile.calls.MissedRecordingStore
        store.all(app)
        runCatching { com.echoledger.mobile.calls.MissedRecordingWorker.onOpen(app) }
        // Since v1.8 (0.3): the Phone app's own recordings are watched for while their import is wanted and allowed.
        com.echoledger.mobile.calls.PhoneAppRecordings.sync(app, graph.settings.current())
        val account = graph.settings.current().account
        if (store.forAccount(store.all(app), account).any { it.waiting } ||
            store.serverCopiesToRead(store.all(app), account).isNotEmpty()
        ) {
            com.echoledger.mobile.calls.MissedUploadWorker.enqueue(app)
        }
    }

    /**
     * A missed recording was looked at (tapped, or its fix button): it leaves Needs action, and its server copy is marked
     * read through the API as soon as the phone is online, whether or not this list loaded that copy.
     */
    fun readMissed(ref: String) = viewModelScope.launch(Dispatchers.IO) {
        com.echoledger.mobile.calls.MissedUploadWorker.seen(getApplication(), ref, dismissed = false)
    }

    /** Swiped away: it leaves Activity (its server copy is marked read as above). */
    fun dismissMissed(ref: String) = viewModelScope.launch(Dispatchers.IO) {
        com.echoledger.mobile.calls.MissedUploadWorker.seen(getApplication(), ref, dismissed = true)
    }

    /** The activity list; null when offline. */
    suspend fun activity(): com.echoledger.mobile.data.ActivityResponse? = withContext(Dispatchers.IO) {
        val asked = com.echoledger.mobile.notify.RetryAllRuns.owner(graph)
        val epoch = graph.accountEpoch.get()
        val answer = runCatching { graph.api()?.activity(30) }.getOrNull()
        if (answer != null) {
            var same = false
            sameAccount(epoch) {
                _activityItems.value = answer.data
                same = true
            }
            if (same) {
                // A Retry all pressed on another device (or the console) runs here once (UX-08, BE-03).
                if (com.echoledger.mobile.notify.RetryAllRuns.follow(graph, answer.retryRequestedAt, asked) > 0) reloadLocal()
                refreshBadge()
            }
        }
        answer
    }

    /** Marks those ids (or all) read; the new unread count, or null when it failed. */
    suspend fun markActivityRead(ids: List<String>? = null): Int? = withContext(Dispatchers.IO) {
        val epoch = graph.accountEpoch.get()
        val unread = runCatching { graph.api()?.markActivityRead(ids) }.getOrNull() ?: return@withContext null
        sameAccount(epoch) {
            _activityItems.value = _activityItems.value?.map { i -> if (ids == null || i.id in ids) i.copy(read = true) else i }
        }
        refreshBadge()
        unread
    }

    private val _badge = MutableStateFlow<com.echoledger.mobile.data.BadgeRead?>(null)

    /**
     * Activity's one number from the server (UX-08, `GET /api/badge`: the same on the desktop and the web console), with
     * when the server worked it out by its own clock: the number counts what the server saw then, so [ActivityBadge.bell]
     * hands a waiting call over to it only by that time, never by the clock now (an old number is kept while offline).
     * Null before its first read, from a server older than it, and for a new account until its own is read, when the
     * phone counts by the server's rules.
     */
    val badge: StateFlow<com.echoledger.mobile.data.BadgeRead?> = _badge.asStateFlow()

    private val _activityItems = MutableStateFlow<List<com.echoledger.mobile.data.ActivityItemDto>?>(null)

    /** The Activity list as last read (for the number counted here when the server's can't be had). */
    val activityItems: StateFlow<List<com.echoledger.mobile.data.ActivityItemDto>?> = _activityItems.asStateFlow()

    /**
     * Reads Activity's number again: on start and resume, with the Activity list, and after acting on an item or a call.
     * A read that fails (offline, the server busy) keeps the last number; a server without the badge (404) counts here.
     */
    fun refreshBadge() = viewModelScope.launch(Dispatchers.IO) {
        val epoch = graph.accountEpoch.get()
        val api = graph.api() ?: return@launch
        val answer = runCatching { api.badge() }
        withContext(Dispatchers.Main.immediate) {
            if (epoch != graph.accountEpoch.get()) return@withContext
            answer.onSuccess { _badge.value = it }
                .onFailure { e -> if (e is com.echoledger.mobile.net.ApiException && e.status == 404) _badge.value = null }
        }
    }

    /** Activity's groups (2.0.0-r: uploads that didn't finish); null when they can't be read (offline, an older server). */
    suspend fun activityGroups(): List<com.echoledger.mobile.data.ActivityGroupDto>? = withContext(Dispatchers.IO) {
        val asked = com.echoledger.mobile.notify.RetryAllRuns.owner(graph)
        runCatching { graph.api()?.activityGroups() }.getOrNull()?.let { answer ->
            com.echoledger.mobile.notify.RetryAllRuns.follow(graph, answer.retryRequestedAt, asked).takeIf { it > 0 }?.let { reloadLocal() }
            answer.data
        }
    }

    /** A group's items, newest first (its line opened); null when they can't be read. */
    suspend fun activityGroup(group: String): List<com.echoledger.mobile.data.ActivityItemDto>? = withContext(Dispatchers.IO) {
        runCatching { graph.api()?.activity(100, group)?.data }.getOrNull()
    }

    /**
     * Retry all (UX-08, BE-03): this phone's failed uploads are sent again at once, and the person's other devices are
     * asked through the server (`POST /api/activity/retry-all`); its time is this phone's run, so it never runs twice
     * here. Offline only when the connection failed; a server that answered with an error (429, 5xx, 401) or an answer
     * that can't be read is "couldn't reach your other devices".
     */
    suspend fun retryAll(): com.echoledger.mobile.ui.v2.activity.RetryAllOutcome = withContext(Dispatchers.IO) {
        val owner = com.echoledger.mobile.notify.RetryAllRuns.owner(graph)
        val here = owner?.let { com.echoledger.mobile.notify.RetryAllRuns.retryFailed(graph, it) } ?: 0
        reloadLocal()
        val asked = runCatching { graph.api()?.retryAll() }
        val requested = asked.getOrNull()?.retryRequestedAt
        if (owner != null && requested != null) com.echoledger.mobile.notify.RetryAllRuns.of(graph).ran(owner, requested)
        refreshBadge()
        com.echoledger.mobile.ui.v2.activity.RetryAllOutcome(
            requestedAt = requested,
            here = here,
            offline = com.echoledger.mobile.core.Problems.isOffline(asked.exceptionOrNull())
        )
    }
    // ---- Undo bin and storage (B17) --------------------------------------------------------------------------------

    /** Recordings in Trash (kept for the server's `trash.keep_hours`); empty when offline. */
    suspend fun bin(): List<BinItemDto> = binOrError().getOrDefault(emptyList())

    /**
     * Trash's list (since 2.0.0): the recordings, or a failure when the server could not be read, so the v2 Trash can
     * tell an empty Trash from one it could not load. The classic Library uses [bin].
     */
    suspend fun binOrError(): Result<List<BinItemDto>> = withContext(Dispatchers.IO) {
        runCatching { (graph.api() ?: throw NotPairedException()).bin().data }
    }

    /**
     * Restores a recording from the bin and syncs it back into the library; [quiet]: the caller says "Restored" itself
     * (with its Keep forever), so no message of its own.
     */
    suspend fun restore(id: String, quiet: Boolean = false): Boolean {
        val ok = withContext(Dispatchers.IO) {
            attempt { graph.api()?.restoreSession(id) ?: error("Not signed in") }
                .onSuccess { if (!quiet) _message.value = "Restored" }
                .onFailure {
                    _message.value = com.echoledger.mobile.core.Problems.text(it, "The recording could not be restored.")
                }.isSuccess
        }
        if (ok) refresh()
        return ok
    }

    /** Erases a binned recording now. */
    suspend fun eraseNow(id: String): Boolean = withContext(Dispatchers.IO) {
        attempt { graph.api()?.eraseFromBin(id) ?: error("Not signed in") }
            .onSuccess {
                // Gone for good: what the phone kept about its call's pictures (MOM-03) goes too.
                com.echoledger.mobile.calls.CallShotsStore.forget(getApplication(), null, id)
                _message.value = "Erased"
            }
            .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The recording could not be erased.") }.isSuccess
    }

    /**
     * Empty Trash: erases each of [ids] for good (and what the phone kept about its call's pictures), as the computer
     * does one by one; how many went. One that could not be erased stays in Trash.
     */
    suspend fun emptyTrash(ids: List<String>): Int = withContext(Dispatchers.IO) {
        val api = graph.api() ?: return@withContext 0
        ids.count { id ->
            runCatching { api.eraseFromBin(id) }
                .onSuccess { com.echoledger.mobile.calls.CallShotsStore.forget(getApplication(), null, id) }
                .isSuccess
        }
    }

    /** The storage meter; null when offline. */
    suspend fun storage(): StorageDto? = withContext(Dispatchers.IO) { runCatching { graph.api()?.storage() }.getOrNull() }
    // ---- Security centre (B16) -------------------------------------------------------------------------------------

    /** Paired devices and the recent audit log; null when offline or unpaired. */
    suspend fun security(): SecurityResponse? = withContext(Dispatchers.IO) { runCatching { graph.api()?.security() }.getOrNull() }

    /** Renames a device (since v1.6); an older server has no rename: it says to rename it in the console. */
    suspend fun renameDevice(id: String, name: String): Boolean = withContext(Dispatchers.IO) {
        try {
            graph.api()?.renameDevice(id, name) ?: error("Not signed in")
            _message.value = "Renamed"
            true
        } catch (e: ApiException) {
            _message.value = if (e.status == 404 || e.status == 405) {
                "Rename it in the console: Account → Devices."
            } else {
                com.echoledger.mobile.core.Problems.text(e, "The phone could not be renamed.")
            }
            false
        } catch (e: Exception) {
            currentCoroutineContext().ensureActive()
            _message.value = "Can't reach the server. Try again."
            false
        }
    }

    /** Revokes another paired device; false (with the server's reason) when it was refused. */
    suspend fun revokeDevice(id: String): Boolean = withContext(Dispatchers.IO) {
        attempt { graph.api()?.revokeDevice(id) ?: error("Not signed in") }
            .onSuccess { _message.value = "Device revoked" }
            .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The device could not be revoked.") }.isSuccess
    }

    /**
     * Deletes a recording and waits for the server's answer (since 2.0.0): the v2 toast says "Moved to Trash · Undo"
     * only after the server accepted it. The classic UI keeps [delete].
     */
    suspend fun deleteAwait(id: String): Result<Unit> = withContext(Dispatchers.IO) {
        runCatching { (graph.api() ?: throw NotPairedException()).deleteSession(id) }
    }.onSuccess { refresh() }

    fun delete(item: LibraryItem) = viewModelScope.launch { deleteAndWait(item) }

    /** Deletes [item] on the server and says whether it went (to Trash); a failure says why, as [delete] does. */
    suspend fun deleteAndWait(item: LibraryItem): Boolean =
        attempt { withContext(Dispatchers.IO) { graph.api()?.deleteSession(item.id) ?: error("Not signed in") } }
            .onSuccess { refresh() }
            .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The recording could not be deleted.") }
            .isSuccess

    /** Names, types and sizes of picked files (read off the main thread). */
    suspend fun describeFiles(uris: List<android.net.Uri>): List<com.echoledger.mobile.share.FileImport.Picked> =
        withContext(Dispatchers.IO) { uris.map { com.echoledger.mobile.share.FileImport.describe(getApplication(), it) } }

    /** Imports picked files with the batch's client and language (since 1.4); says what happened when done. */
    suspend fun importFiles(
        files: List<com.echoledger.mobile.share.FileImport.Picked>,
        clientId: String?,
        language: String?,
        /** False: the screen says the outcome in its own words (the v2 import sheet). */
        say: Boolean = true
    ): com.echoledger.mobile.share.FileImport.Summary = withContext(Dispatchers.IO) {
        com.echoledger.mobile.share.FileImport.import(getApplication(), graph, files, clientId, language).also {
            reloadLocal()
            if (say) _message.value = it.message()
        }
    }

    /**
     * Deletes a recording that never reached the server (waiting to upload, or its upload failed). This phone has its
     * only copy, so the Library and Record ask first (since v1.8.1, bugs P-002 and P-004). One that started uploading
     * meanwhile is left alone; a server session its captions opened is deleted too.
     */
    fun deleteNotUploaded(id: String) = viewModelScope.launch(Dispatchers.IO) {
        val rec = graph.recordings.get(id) ?: return@launch
        if (rec.state == "uploading") {
            _message.value = "It is uploading now, so it was not deleted. It will be in your Library in a moment."
            return@launch
        }
        UploadWorker.cancel(getApplication(), id)
        Decisions.apply(getApplication(), id, keep = false)
        reloadLocal()
        _message.value = "Recording deleted"
    }

    /** Removes a row that only reported something (an import the Library already had). */
    fun dismissLocal(id: String) = viewModelScope.launch(Dispatchers.IO) {
        graph.recordings.delete(id)
        reloadLocal()
    }

    /**
     * "Switch back to classic" or "Try the new design" (since 2.0.0-a): the server keeps the choice, its answer is stored
     * and the config is read again; the screens follow on the next one opened.
     */
    fun setClassicUi(classic: Boolean) {
        viewModelScope.launch { applyClassicUi(classic) }
    }

    /** [setClassicUi]'s work: true once the server took the choice. */
    suspend fun applyClassicUi(classic: Boolean): Boolean {
        val answer = withContext(Dispatchers.IO) { attempt { graph.api()?.setClassicUi(classic) }.getOrNull() }
        if (answer == null) {
            _message.value = "Can't reach the server. Try again."
            return false
        }
        graph.settings.update { it.copy(uiFlags = answer.uiFlags, uiClassic = answer.uiClassic) }
        refresh().join()
        return true
    }

    /** Says that the server refused a design change with an error (not that it could not be reached). */
    fun designFailed() {
        _message.value = "The design could not be changed. Try again."
    }

    /** What [chooseDesign] came to. [Failed]: the server answered with an error (500, 401, 403…); nothing changed. */
    enum class DesignAnswer { Taken, NotAvailable, OnThisPhone, Failed }

    /**
     * "Try the new design" ([design] `"v2"`) or "Switch back to classic" (`"classic"`), since 2.0.0-g: the server keeps the
     * choice and its answer is stored, then the config is read again ([DesignAnswer.Taken]). `422 design_not_available`:
     * nothing to try for this account ([DesignAnswer.NotAvailable]). A server too old for `{"design": …}` (it answers
     * without `ui_design`, or refuses the body with a 404 or another 422) gets the 2.0.0-a body `{"classic": …}`, and the
     * choice stays on this phone, as it does when no server can be reached ([DesignAnswer.OnThisPhone]). Any other error
     * keeps nothing ([DesignAnswer.Failed]).
     */
    suspend fun chooseDesign(design: String?): DesignAnswer {
        val api = graph.api() ?: return DesignAnswer.OnThisPhone
        val answer = withContext(Dispatchers.IO) { runCatching { api.setDesign(design) } }
        val dto = answer.getOrNull()
        val failure = answer.exceptionOrNull() as? com.echoledger.mobile.net.ApiException
        return when {
            dto?.uiDesign != null -> {
                graph.settings.update { it.copy(uiFlags = dto.uiFlags, uiClassic = dto.uiClassic, uiDesign = dto.uiDesign) }
                refresh().join()
                DesignAnswer.Taken
            }

            failure?.code == "design_not_available" -> DesignAnswer.NotAvailable

            // Not reachable (no answer at all): kept here until it is. Signed out (401) is not that.
            answer.exceptionOrNull().let {
                it is java.io.IOException && failure == null && it !is com.echoledger.mobile.net.NotPairedException
            } -> DesignAnswer.OnThisPhone

            dto != null || com.echoledger.mobile.ui.v2.shell.DesignServer.tooOld(failure) -> {
                // 2.0.0-a: {"classic": true} is classic, false is the default; the flags it answers are stored.
                val older = withContext(Dispatchers.IO) { runCatching { api.setClassicUi(design == "classic") }.getOrNull() }
                older?.let { o -> graph.settings.update { it.copy(uiFlags = o.uiFlags, uiClassic = o.uiClassic) } }
                DesignAnswer.OnThisPhone
            }

            else -> DesignAnswer.Failed
        }
    }

    /** Retries one recording the server refused (e.g. after fixing the cause). */
    fun retryUpload(id: String) = viewModelScope.launch(Dispatchers.IO) {
        // Only a failed upload is retried, checked in the same step as the change: a second tap, once the first has
        // queued it or the upload has started, changes nothing and schedules nothing more.
        var retried = false
        graph.recordings.update(id) {
            if (it.state == "failed") it.copy(state = "queued", lastError = null).also { retried = true } else it
        }
        if (!retried) return@launch
        UploadWorker.retryNow(getApplication(), id)
        reloadLocal()
    }

    /** The app was opened: a sign-out that its server could not be told of yet is told now, whoever is signed in. */
    fun tellSignOuts() = viewModelScope.launch(Dispatchers.IO) { SignOutWorker.soon(getApplication()) }

    /** Restarts every upload that is waiting out a retry back-off, so opening the app never leaves one stuck. */
    fun retryPending() = viewModelScope.launch(Dispatchers.IO) {
        graph.recordings.all().filter { it.state == "queued" }.forEach { UploadWorker.retryNow(getApplication(), it.id) }
        com.echoledger.mobile.calls.AddScreenshotsWorker.again(getApplication(), graph.settings.current().reader)
        reloadLocal()
    }

    /** "Use Urdu for Acme from now on?" after a language change on a waiting recording; null when nothing is asked. */
    data class LearnLanguage(val recordingId: String, val clientId: String, val question: String, val language: String?)

    private val _learn = MutableStateFlow<LearnLanguage?>(null)
    val learn: StateFlow<LearnLanguage?> = _learn.asStateFlow()

    /**
     * A change of what the waiting recording [id] says of itself: only its own person makes one. The recording as it is after
     * it; null when it is somebody else's ([isReadableBy]) or gone, and then nothing changes.
     */
    private suspend fun changeWords(id: String, change: (LocalRecording) -> LocalRecording): LocalRecording? {
        val reader = graph.settings.current().reader
        var theirs = false
        val now = graph.recordings.update(id) { rec ->
            theirs = rec.isReadableBy(reader)
            if (theirs) change(rec) else rec
        }
        return now?.takeIf { theirs }
    }

    /** The title typed on a waiting call's card (blank = let the server name it; the server allows 200 characters). */
    fun setPendingTitle(id: String, title: String) = viewModelScope.launch(Dispatchers.IO) {
        changeWords(id) { it.copy(title = title.trim().take(200).ifBlank { null }) } ?: return@launch
        reloadLocal()
    }

    /** The client chosen on a waiting call's card (null = no client). */
    fun setPendingClient(id: String, clientId: String?) = viewModelScope.launch(Dispatchers.IO) {
        changeWords(id) {
            it.copy(clientId = clientId, pickedClient = clientId, pickedNoClient = clientId == null, pickedFile = null)
        } ?: return@launch
        reloadLocal()
    }

    /** The language chip of a waiting recording: Keep transcribes in it. */
    fun setPendingLanguage(id: String, language: String?) = viewModelScope.launch(Dispatchers.IO) {
        val updated = changeWords(id) { it.copy(language = Languages.canonical(language)) } ?: return@launch
        reloadLocal()
        val client = updated.clientId?.let { cid -> _clients.value.firstOrNull { it.id == cid } }
        val question = client?.let { Languages.learnPrompt(it.name, it.language, updated.language) }
        _learn.value = if (client != null && question != null) LearnLanguage(id, client.id, question, updated.language) else null
    }

    fun answerLearn(yes: Boolean) = viewModelScope.launch(Dispatchers.IO) {
        val asked = _learn.value ?: return@launch
        _learn.value = null
        if (!yes) return@launch
        val epoch = graph.accountEpoch.get()
        runCatching { graph.api()?.setClientLanguage(asked.clientId, asked.language) }
            .onSuccess {
                sameAccount(epoch) {
                    _clients.value =
                        _clients.value.map { if (it.id == asked.clientId) it.copy(language = asked.language) else it }
                }
            }
            .onFailure { _message.value = com.echoledger.mobile.core.Problems.text(it, "The project could not be updated.") }
    }

    /**
     * Keep or Discard; a [title] typed on the card is stored first, in the same step, so the upload always carries it.
     * [transcribe] false keeps the audio only (Save all as audio only, 2.0.5); null leaves the server's default.
     */
    fun decide(id: String, keep: Boolean, title: String? = null, transcribe: Boolean? = null) = viewModelScope.launch(Dispatchers.IO) {
        if (keep && title != null) changeWords(id) { it.copy(title = title.trim().take(200).ifBlank { null }) }
        Decisions.apply(getApplication(), id, keep, transcribe)
        reloadLocal()
        // A decided call the server counted (it had its session) leaves Activity's number.
        refreshBadge()
    }

    /** Restore on Activity's "Skipped N short calls" (since v1.5): the call is kept and uploads now. */
    fun restoreSkipped(id: String) = viewModelScope.launch(Dispatchers.IO) {
        Decisions.restoreSkipped(getApplication(), id)
        reloadLocal()
        say("Restored: it uploads now", com.echoledger.mobile.core.NoticeTarget.Library)
    }

    fun updateSettings(transform: (AppSettings) -> AppSettings) = viewModelScope.launch { graph.settings.update(transform) }

    // ---- Onboarding and settings files (B19) ------------------------------------------------------------------------

    /**
     * The server's interface flags, read now and kept as the config read keeps them (the first-run wizard, after sign-in,
     * decides its design from them); null when signed out or the server does not answer.
     */
    suspend fun interfaceFlags(): com.echoledger.mobile.ui.v2.shell.UiFlags? {
        val config = withContext(Dispatchers.IO) { runCatching { graph.api()?.config() }.getOrNull() } ?: return null
        graph.settings.update { it.copy(uiFlags = config.uiFlags, uiClassic = config.uiClassic, uiDesign = config.uiDesign) }
        return com.echoledger.mobile.ui.v2.shell.UiFlags(config.uiFlags, config.uiClassic, server = config.uiDesign)
    }

    /** Ends the first-run wizard for good; the consent box of its last step is recorded when ticked. */
    fun finishOnboarding(consent: Boolean = false) = updateSettings {
        // Someone new to the app has nothing "new" to be told about (What's New is for an update).
        it.copy(
            onboardingDone = true,
            consentAcknowledged = it.consentAcknowledged || consent,
            whatsNewSeen = com.echoledger.mobile.ui.v2.shell.WhatsNew.RELEASE
        )
    }

    /** Writes the portable settings (never the pairing, token or lock) to a file the user picked. */
    fun exportSettingsTo(uri: android.net.Uri) = viewModelScope.launch(Dispatchers.IO) {
        try {
            val text = SettingsTransfer.export(graph.settings.current())
            val out = getApplication<Application>().contentResolver.openOutputStream(uri, "wt") ?: error("no stream")
            out.use { it.write(text.toByteArray()) }
            _message.value = "Settings saved"
        } catch (e: Exception) {
            _message.value = "The settings could not be saved."
        }
    }

    /** Applies a settings file the user picked; the pairing, token and lock stay as they are. */
    fun importSettingsFrom(uri: android.net.Uri) = viewModelScope.launch(Dispatchers.IO) {
        val text = try {
            getApplication<Application>().contentResolver.openInputStream(uri)?.use { input ->
                // At most one byte past the limit is read, so a huge file is refused without being loaded.
                val bytes = ByteArray(SettingsTransfer.MAX_BYTES + 1)
                var read = 0
                while (read < bytes.size) {
                    val n = input.read(bytes, read, bytes.size - read)
                    if (n < 0) break
                    read += n
                }
                String(bytes, 0, read, Charsets.UTF_8)
            } ?: error("no stream")
        } catch (e: Exception) {
            _message.value = "The file could not be read."
            return@launch
        }
        when (val result = SettingsTransfer.import(text, graph.settings.current())) {
            is SettingsTransfer.Result.Rejected -> _message.value = result.reason

            is SettingsTransfer.Result.Applied -> {
                graph.settings.update { current ->
                    (SettingsTransfer.import(text, current) as? SettingsTransfer.Result.Applied)?.settings
                        ?: current
                }
                _message.value = "Settings imported"
            }
        }
    }

    private val _captureTest = MutableStateFlow<com.echoledger.mobile.recording.CaptureTest.Result?>(null)
    val captureTest: StateFlow<com.echoledger.mobile.recording.CaptureTest.Result?> = _captureTest.asStateFlow()

    private val _captureTesting = MutableStateFlow(false)
    val captureTesting: StateFlow<Boolean> = _captureTesting.asStateFlow()

    private val _farSideTest = MutableStateFlow<String?>(null)

    /** The helper's far-side self-test: null (not run), "running", "ok …" or "fail: …" (since v1.3). */
    val farSideTest: StateFlow<String?> = _farSideTest.asStateFlow()

    /** Setup → Call capture → Test the other side: arms the voice-call mix and hears a soft beep back (1-2 s, no call needed). */
    fun runFarSideTest() = viewModelScope.launch {
        val helper = graph.helper.helper
        if (helper == null) {
            _farSideTest.value = "fail: the helper is not running. Connect it above first."
            return@launch
        }
        _farSideTest.value = "running"
        _farSideTest.value = withContext(Dispatchers.IO) {
            runCatching { helper.selfTest() }.getOrElse { "fail: ${it.message ?: "the helper is too old: restart it"}" }
        }
        com.echoledger.mobile.recording.CaptureLog.add(getApplication(), "far-side test", _farSideTest.value.orEmpty())
    }

    /** Setup → Call capture → Test call capture (about ten seconds; nothing is kept or uploaded). */
    fun runCaptureTest() = viewModelScope.launch {
        if (_captureTesting.value) return@launch
        if (com.echoledger.mobile.recording.RecordingService.isRecording) {
            _message.value = "Stop the recording first, then run the test."
            return@launch
        }
        _captureTesting.value = true
        _captureTest.value = null
        try {
            val settings = graph.settings.current()
            _captureTest.value = com.echoledger.mobile.recording.CaptureTest.run(
                getApplication(),
                graph.helper.helper,
                graph.helper.state.value.stale,
                com.echoledger.mobile.recording.CaptureTest.micSourceFor(settings.micSource)
            )
        } finally {
            _captureTesting.value = false
        }
    }

    /** The text "Copy diagnostics" puts on the clipboard (no audio, names or numbers), read off the main thread. */
    suspend fun captureDiagnostics(): String = withContext(Dispatchers.IO) {
        val h = graph.helper.state.value
        val state = if (h.connected) {
            val caps = runCatching { graph.helper.helper?.capabilities() }.getOrNull()
            val build = h.helperBuild?.let { ", helper build $it" }.orEmpty()
            "connected via ${h.source}, uid ${h.helperUid}${if (h.stale) ", older version" else ""}$build${caps?.let { " ($it)" } ?: ""}"
        } else {
            "not connected (${h.error ?: "never started"})"
        } + (
            // The last capture problem in the helper's or Android's own words (Setup shows it in plain words).
            com.echoledger.mobile.recording.CaptureProblems.load(getApplication())?.let { "; last capture problem ${it.at}: ${it.message}" }
                .orEmpty()
            )
        // Since v1.8: what the helper says of each player now (uid, state, usage), as Live Translate reads it; only the
        // apps picked for Live Translate are named.
        val players = if (h.connected) com.echoledger.mobile.translate.AudioProbe.lines(graph.helper.players()) else emptyList()
        val lt = graph.settings.current().liveTranslate
        val picked = (lt.watch.apps + lt.game.games).distinct()
        com.echoledger.mobile.recording.CaptureLog.report(getApplication(), state, players, picked)
    }

    fun connectShizuku() {
        val h = graph.helper
        when {
            !h.shizukuAvailable() -> say(
                "Shizuku is not running. Start it (Wireless debugging) and try again.",
                com.echoledger.mobile.core.NoticeTarget.Ready
            )

            !h.shizukuPermissionGranted() -> h.requestShizukuPermission()

            !h.bindShizuku() -> say("Could not start the capture helper through Shizuku.", com.echoledger.mobile.core.NoticeTarget.Ready)
        }
    }

    /** Ready check → Restart: the helper is stopped and started again through Shizuku (an older one gets this version). */
    fun restartHelper() {
        val h = graph.helper
        if (!h.shizukuAvailable()) {
            say("Shizuku is not running. Start it (Wireless debugging) and try again.", com.echoledger.mobile.core.NoticeTarget.Ready)
            return
        }
        h.unbindShizuku()
        if (!h.bindShizuku()) say("Could not start the capture helper through Shizuku.", com.echoledger.mobile.core.NoticeTarget.Ready)
    }

    /** What a promo code does (since v1.6.2), for the upgrade sheet. */
    sealed interface PromoResult {
        data class Valid(val promo: com.echoledger.mobile.data.PromoCheckDto) : PromoResult
        data class OtherPlan(val plan: String, val text: String) : PromoResult
        data class Invalid(val text: String) : PromoResult

        /** An older server has no promo codes: the sheet hides the field. */
        data object Unsupported : PromoResult
    }

    suspend fun checkPromo(code: String, plan: String?): PromoResult = try {
        withContext(Dispatchers.IO) { graph.api()?.checkPromo(code, plan) }?.let { PromoResult.Valid(it) }
            ?: PromoResult.Invalid("Sign in again to use a promo code.")
    } catch (e: ApiException) {
        when {
            e.status == 404 || e.status == 405 -> PromoResult.Unsupported
            e.code == "promo_other_plan" -> PromoResult.OtherPlan(e.planKey.orEmpty(), e.message ?: "This code is for another plan.")
            e.status == 429 -> PromoResult.Invalid("Too many tries. Wait a minute, then try again.")
            else -> PromoResult.Invalid(e.message ?: "That promo code does not work.")
        }
    } catch (e: Exception) {
        PromoResult.Invalid("Can't reach the server. Try again.")
    }

    /** "Request upgrade" (since v1.6): asks for [plan]; the answer carries the owner's payment instructions. */
    suspend fun requestUpgrade(plan: String, message: String?, promoCode: String? = null): com.echoledger.mobile.data.UpgradeRequestDto? =
        requestUpgradeAttempt(plan, message, promoCode).also { it.error?.let { text -> _message.value = text } }.value

    /** "Request" in the upgrade flow (since v1.7): the error stays in the flow instead of a passing message. */
    suspend fun requestUpgradeAttempt(
        plan: String,
        message: String?,
        promoCode: String? = null
    ): Attempt<com.echoledger.mobile.data.UpgradeRequestDto> {
        val answer = try {
            withContext(Dispatchers.IO) { graph.api()?.requestUpgrade(plan, message, promoCode) }
        } catch (e: ApiException) {
            // Already asked: the open request is the answer, so the flow shows its status.
            if (e.code == "request_pending") return Attempt(loadUpgradeRequest(), null)
            return Attempt(
                null,
                if (e.status ==
                    429
                ) {
                    "You have asked a few times today. Try again tomorrow."
                } else {
                    com.echoledger.mobile.core.Problems.text(e, "That didn't work. Try again.")
                }
            )
        } catch (e: Exception) {
            return Attempt(null, "Can't reach the server. Try again.")
        } ?: return Attempt(null, "Sign in again to upgrade.")
        storeRequest(answer)
        // A 100 % promo code switches the plan on at once: read the new plan now.
        if (answer.status == "approved") refresh()
        return Attempt(answer, null)
    }

    /** The preview of a plan change (since 2.0.0-ap): ready, not on this server (show the old flow), or failed. */
    sealed interface PlanPreview {
        data class Ready(val change: com.echoledger.mobile.data.PlanChangeDto) : PlanPreview

        data object Unsupported : PlanPreview

        data class Failed(val text: String) : PlanPreview
    }

    /** `GET /api/v1/plan-change?plan=`: what moving to [plan] would do, before the person asks. */
    suspend fun planChangePreview(plan: String): PlanPreview = try {
        withContext(Dispatchers.IO) { graph.api()?.planChange(plan) }?.let { PlanPreview.Ready(it) }
            ?: PlanPreview.Failed(com.echoledger.mobile.core.Problems.SIGN_IN)
    } catch (e: ApiException) {
        if (e.status == 404 ||
            e.status == 405
        ) {
            PlanPreview.Unsupported
        } else {
            PlanPreview.Failed(com.echoledger.mobile.core.Problems.text(e, "That didn't work. Try again."))
        }
    } catch (e: Exception) {
        PlanPreview.Failed("Can't reach the server. Try again.")
    }

    /**
     * Asks for [plan] (since 2.0.0-ap, higher or lower): [confirmRetention] once the person ticked that older recordings
     * will move to Trash. A plan that costs nothing is approved at once: the plan is read again. The plan change's own
     * refusals (`not_allowed`, `plan_change_waiting`, `needs_confirm`) come back as such, for the screen's own words.
     */
    suspend fun askForPlan(
        plan: String,
        message: String? = null,
        promoCode: String? = null,
        confirmRetention: Boolean = false
    ): com.echoledger.mobile.core.PlanAsk {
        val answer = try {
            withContext(Dispatchers.IO) { graph.api()?.requestUpgrade(plan, message, promoCode, confirmRetention) }
        } catch (e: ApiException) {
            if (e.code == "request_pending") {
                return loadUpgradeRequest()?.let { com.echoledger.mobile.core.PlanAsk.Asked(it) }
                    ?: com.echoledger.mobile.core.PlanAsk.Failed("That didn't work. Try again.")
            }
            return com.echoledger.mobile.core.PlanAsk.of(e) ?: com.echoledger.mobile.core.PlanAsk.Failed(
                if (e.status ==
                    429
                ) {
                    "You have asked a few times today. Try again tomorrow."
                } else {
                    com.echoledger.mobile.core.Problems.text(e, "That didn't work. Try again.")
                }
            )
        } catch (e: Exception) {
            return com.echoledger.mobile.core.PlanAsk.Failed("Can't reach the server. Try again.")
        } ?: return com.echoledger.mobile.core.PlanAsk.Failed(com.echoledger.mobile.core.Problems.SIGN_IN)
        storeRequest(answer)
        if (answer.status == "approved") refresh()
        return com.echoledger.mobile.core.PlanAsk.Asked(answer)
    }

    /** Cancel this change (since 2.0.0-ap): the change waiting to start is gone at once here, then the plan is read again. */
    suspend fun cancelPlanChange(): com.echoledger.mobile.core.PlanCancel {
        val request = try {
            withContext(Dispatchers.IO) { graph.api()?.cancelPlanChange() }
        } catch (e: ApiException) {
            return com.echoledger.mobile.core.PlanCancel.of(e)
                ?: com.echoledger.mobile.core.PlanCancel.Failed(com.echoledger.mobile.core.Problems.text(e, "That didn't work. Try again."))
        } catch (e: Exception) {
            return com.echoledger.mobile.core.PlanCancel.Failed("Can't reach the server. Try again.")
        }
        graph.settings.update { it.copy(plan = it.plan.copy(next = null, upgrade = request ?: it.plan.upgrade)) }
        refresh()
        return com.echoledger.mobile.core.PlanCancel.Done(request)
    }

    /** What a receipt step did (since v1.7): the new state, or the words to show next to the button. */
    data class Attempt<T>(val value: T?, val error: String?)

    private fun receiptError(e: ApiException): String = when (e.code) {
        "too_large" -> "That file is over 5 MB. Send a screenshot instead."

        "validation_failed" -> "Send a picture (JPG, PNG or WebP) or a PDF without a password."

        "too_many_proofs" -> "You can send 3 files at a time. Remove one first."

        "proof_locked" -> "That receipt was already sent, so it stays."

        "proof_required" -> "Add a receipt or the transaction ID first."

        "request_decided" -> "This request is already closed. Pull to refresh."

        else -> if (e.status ==
            429
        ) {
            "Too many tries. Wait a minute, then try again."
        } else {
            com.echoledger.mobile.core.Problems.text(e, "That didn't work. Try again.")
        }
    }

    /** Moves on with each request the server answered (asked for, sent, cancelled): see [loadUpgradeRequest]. */
    private val requestAnswers = java.util.concurrent.atomic.AtomicLong()

    private suspend fun storeRequest(request: com.echoledger.mobile.data.UpgradeRequestDto?) {
        requestAnswers.incrementAndGet()
        graph.settings.update { it.copy(plan = it.plan.copy(upgrade = request)) }
    }

    /**
     * The newest upgrade request in full (Plan & usage and Request status read it when they open). A read begun before the
     * person asked, sent a receipt or cancelled can answer after it: it is older, so it changes nothing.
     */
    suspend fun loadUpgradeRequest(): com.echoledger.mobile.data.UpgradeRequestDto? {
        val answers = requestAnswers.get()
        val latest = runCatching { withContext(Dispatchers.IO) { graph.api()?.latestUpgradeRequest() } }.getOrElse {
            return graph.settings.current().plan.upgrade
        }
        graph.settings.update { if (requestAnswers.get() == answers) it.copy(plan = it.plan.copy(upgrade = latest)) else it }
        return if (requestAnswers.get() == answers) latest else graph.settings.current().plan.upgrade
    }

    /**
     * Adds one receipt from [uri]: a picture is redrawn as a JPEG of at most 2560 px on the long side (no location or
     * camera data leaves the phone; the server re-encodes it again), a PDF is sent as it is.
     */
    suspend fun uploadReceipt(requestId: String, uri: android.net.Uri): Attempt<com.echoledger.mobile.data.ProofDto> {
        val context = getApplication<android.app.Application>()
        val prepared = withContext(Dispatchers.IO) {
            runCatching { com.echoledger.mobile.core.Receipts.prepare(context.contentResolver, uri) }.getOrNull()
        } ?: return Attempt(null, "That file can't be read. Try a screenshot.")
        if (prepared.bytes.size > com.echoledger.mobile.core.Receipts.MAX_BYTES) {
            return Attempt(null, "That file is over 5 MB. Send a screenshot instead.")
        }
        return try {
            val proof = withContext(Dispatchers.IO) { graph.api()?.uploadProof(requestId, prepared.name, prepared.mime, prepared.bytes) }
                ?: return Attempt(null, "Sign in again to send a receipt.")
            loadUpgradeRequest()
            Attempt(proof, null)
        } catch (e: ApiException) {
            Attempt(null, receiptError(e))
        } catch (e: Exception) {
            Attempt(null, "Can't reach the server. Try again.")
        }
    }

    suspend fun removeReceipt(requestId: String, proofId: String): String? = try {
        withContext(Dispatchers.IO) { graph.api()?.deleteProof(requestId, proofId) }
        loadUpgradeRequest()
        null
    } catch (e: ApiException) {
        receiptError(e)
    } catch (e: Exception) {
        "Can't reach the server. Try again."
    }

    suspend fun receiptImage(requestId: String, proofId: String, variant: String = "thumb"): ByteArray? =
        runCatching { withContext(Dispatchers.IO) { graph.api()?.proofImage(requestId, proofId, variant) } }.getOrNull()

    /** "Send receipt": the files added so far and/or the transaction ID go to staff for checking. */
    suspend fun sendReceipt(
        requestId: String,
        reference: String?,
        payerName: String?
    ): Attempt<com.echoledger.mobile.data.UpgradeRequestDto> = try {
        val request = withContext(Dispatchers.IO) { graph.api()?.markPaid(requestId, reference, payerName) }
            ?: return Attempt(null, "Sign in again to send a receipt.")
        storeRequest(request)
        Attempt(request, null)
    } catch (e: ApiException) {
        Attempt(null, receiptError(e))
    } catch (e: Exception) {
        Attempt(null, "Can't reach the server. Try again.")
    }

    suspend fun cancelUpgradeRequest(requestId: String): Attempt<com.echoledger.mobile.data.UpgradeRequestDto> = try {
        val request = withContext(Dispatchers.IO) { graph.api()?.cancelUpgradeRequest(requestId) }
            ?: return Attempt(null, "Sign in again to cancel the request.")
        storeRequest(request)
        Attempt(request, null)
    } catch (e: ApiException) {
        Attempt(null, receiptError(e))
    } catch (e: Exception) {
        Attempt(null, "Can't reach the server. Try again.")
    }

    /** Account → Transcription key (since v1.6, the Free plan): saves this person's own Groq key on the server. */
    suspend fun saveTranscriptionKey(key: String): Boolean {
        val saved = try {
            withContext(Dispatchers.IO) { graph.api()?.setTranscriptionKey(key) }
        } catch (e: ApiException) {
            _message.value =
                if (e.code == "invalid_key") {
                    "Groq did not accept that key. Copy it again from console.groq.com."
                } else {
                    com.echoledger.mobile.core.Problems.text(e, "The key could not be saved.")
                }
            null
        } catch (e: Exception) {
            currentCoroutineContext().ensureActive()
            _message.value = "Can't reach the server. Try again."
            null
        } ?: return false
        graph.settings.update { it.copy(plan = it.plan.copy(transcriptionKey = saved), ownKeySavedAt = java.time.Instant.now().toString()) }
        _message.value = "Key saved. New recordings are transcribed with it."
        return true
    }

    suspend fun removeTranscriptionKey() {
        attempt { withContext(Dispatchers.IO) { graph.api()?.deleteTranscriptionKey() } }.onSuccess {
            graph.settings.update { it.copy(plan = it.plan.copy(transcriptionKey = null)) }
            _message.value = "Key removed"
        }.onFailure { _message.value = "Can't reach the server. Try again." }
    }

    fun adbCommand(): String = graph.helper.adbCommand()

    /** Send to my admin on the device check (since v1.5): the only thing that uploads it. */
    suspend fun sendDeviceReport(facts: com.echoledger.mobile.core.PhoneFacts, rows: List<com.echoledger.mobile.core.CheckRow>) {
        workspaceCall("The report could not be sent.") { it.reportDevice(facts, rows) } ?: return
        // Contact support says which report goes with a message (Help v2): the time it reached the server.
        graph.deviceReports.sent()
        _message.value = "Sent to your admin"
    }

    // ---- Test translate (since v1.3, plan B3) ---------------------------------------------------------------------

    private val _testFeed = MutableStateFlow<com.echoledger.mobile.translate.TranslateFeed?>(null)

    /** The box text of the running test (null when none ran), for the preview on the Game and Watch pages. */
    val testFeed: StateFlow<com.echoledger.mobile.translate.TranslateFeed?> = _testFeed.asStateFlow()

    private var testJob: kotlinx.coroutines.Job? = null

    /**
     * Speaks the mode's test sentence with the phone's text-to-speech and plays it through Live Translate (Soniox,
     * the phone's real settings) at its real pace, so the preview shows what the box would show.
     */
    fun testTranslate(mode: com.echoledger.mobile.translate.TranslateMode) {
        testJob?.cancel()
        testJob = viewModelScope.launch(Dispatchers.IO) {
            _testFeed.value = com.echoledger.mobile.translate.TranslateFeed(
                status = com.echoledger.mobile.translate.TranslateFeed.Status.CONNECTING,
                notice = "Preparing the test voice…"
            )
            val (locale, text) = com.echoledger.mobile.translate.TestTranslate.sentence(mode)
            val wav = com.echoledger.mobile.translate.TestTranslate.synthesize(getApplication(), locale, text)
            val frames = wav?.let { com.echoledger.mobile.translate.TestTranslate.frames(it) }.orEmpty()
            if (frames.isEmpty()) {
                _testFeed.value = com.echoledger.mobile.translate.TranslateFeed(
                    status = com.echoledger.mobile.translate.TranslateFeed.Status.STOPPED,
                    notice = "This phone has no ${locale.displayLanguage} voice for the test. Add it in Settings → Text-to-speech."
                )
                return@launch
            }
            val prefs = graph.settings.current().liveTranslate
            val (target, hints, speed) = if (mode == com.echoledger.mobile.translate.TranslateMode.GAME) {
                Triple(prefs.game.target, prefs.game.spoken, prefs.game.speed)
            } else {
                Triple(prefs.watch.target, prefs.watch.spoken, prefs.watch.speed)
            }
            val usage = com.echoledger.mobile.translate.TranslateUsage(getApplication())
            val session = com.echoledger.mobile.translate.LiveTranslateSession(
                okhttp3.OkHttpClient(),
                this,
                com.echoledger.mobile.translate.SpeedPreset.of(speed),
                fetchToken = {
                    val api = graph.api()
                        ?: throw com.echoledger.mobile.translate.TokenUnavailable("Sign in on this phone first.", permanent = true)
                    try {
                        api.liveTranslateToken(mode.key, target, hints, continueOverBudget = prefs.budgetOverrideMonth == usage.month())
                    } catch (e: com.echoledger.mobile.net.ApiException) {
                        throw com.echoledger.mobile.translate.TokenUnavailable(
                            com.echoledger.mobile.translate.TranslateStatus.tokenProblem(e),
                            permanent = true
                        )
                    }
                },
                // Its streams and keys are reported as the service's are (API 2.0.0-bx: every key the server gives is).
                usage = com.echoledger.mobile.translate.TranslateUsageReports(getApplication()) { mode }
            )
            val watcher = launch {
                session.feed.collect {
                    _testFeed.value = it
                    when (it.status) {
                        com.echoledger.mobile.translate.TranslateFeed.Status.STOPPED ->
                            com.echoledger.mobile.translate.TranslateStatus.remember(getApplication(), it.notice)

                        com.echoledger.mobile.translate.TranslateFeed.Status.LIVE ->
                            com.echoledger.mobile.translate.TranslateStatus.remember(getApplication(), null)

                        else -> Unit
                    }
                }
            }
            frames.forEach { frame ->
                session.send(listOf(frame))
                delay(100)
            }
            session.speechEnded()
            delay(4_000)
            session.stop()
            watcher.cancel()
        }
    }

    fun clearTestTranslate() {
        testJob?.cancel()
        _testFeed.value = null
    }

    // ---- Audio probe (since v1.3, plan B0) ------------------------------------------------------------------------

    /** The players the helper sees right now, or why it gave no answer (no helper, a failed call, a stale helper). */
    suspend fun probePlayers(): com.echoledger.mobile.translate.HelperPlayers = withContext(Dispatchers.IO) { graph.helper.players() }

    /**
     * Arms a mix for [player]'s app (beside the picked games), then captures [seconds] of its sound: the 16 kHz PCM
     * and why nothing came, if so. [onLevel] gets the level (0-1) of each 100 ms.
     */
    suspend fun probeCapture(
        player: com.echoledger.mobile.translate.ProbePlayer,
        seconds: Int,
        onLevel: (Float) -> Unit
    ): Pair<ShortArray, String?> = withContext(Dispatchers.IO) {
        val h = graph.helper.helper ?: return@withContext ShortArray(0) to "The capture helper is not running."
        val source = com.echoledger.mobile.translate.HelperAppSource(
            h,
            player.uid,
            if (player.voiceChat) player.usage else 0,
            voiceChat = player.voiceChat
        )
        val frames = java.util.Collections.synchronizedList(mutableListOf<ShortArray>())
        val problem = source.start({ frame ->
            frames += frame
            onLevel((com.echoledger.mobile.translate.SpeechGate.rms(frame) / 8_000.0).toFloat().coerceIn(0f, 1f))
        }, {})
        if (problem != null) return@withContext ShortArray(0) to problem
        delay(seconds * 1_000L)
        source.stop()
        val all = synchronized(frames) { frames.flatMap { it.asList() }.toShortArray() }
        all to null
    }

    companion object {
        /** How often the live status reads the waiting calls at most. */
        const val WAITING_EVERY_MS = 30_000L

        /** How long a transcript may take to be read again after an edit without an answer, until the phone says it failed. */
        private const val LINE_READ_MS = 10_000L

        /** Recordings remembered for Sort by Recently opened. */
        private const val OPENED_KEEP = 300

        /** The production server from the build (BuildConfig.DEFAULT_SERVER); tests set it to "" so nothing reaches it. */
        @Volatile var defaultServer: String = BuildConfig.DEFAULT_SERVER

        /** `409 ai_unavailable`: the server has no AI provider set up (call notes, the brief and Ask). */
        const val AI_NOT_SET_UP = "The AI assistant is not set up on the server yet."

        /** The same sentence as the classic Ask's. */
        const val ASK_FAILED = "The AI assistant could not answer right now. Try again in a minute."

        /** `409 no_transcript` (since 2.0.0-o). */
        const val NOTHING_TO_ASK = "There is nothing transcribed to ask about yet. Ask again once a transcript is ready."

        /**
         * A failed Ask in words for people: by its code, else [com.echoledger.mobile.core.Problems] (a bare status such
         * as "Request failed (502)" or a connection's own text never shows).
         */
        internal fun askFailure(e: Throwable): AskOutcome.Failed {
            val refused = e as? ApiException
            val words = when (refused?.code) {
                "ai_unavailable" -> AI_NOT_SET_UP

                // Since 2.0.0-o: a recording (or every recording) with no finished transcript.
                "no_transcript" -> NOTHING_TO_ASK

                else -> com.echoledger.mobile.core.Problems.text(e, ASK_FAILED)
            }
            val offline = refused == null && words == com.echoledger.mobile.core.Problems.OFFLINE
            return AskOutcome.Failed(offline = offline, status = refused?.status, code = refused?.code, words = words)
        }

        const val NOT_A_PAIRING_QR = "That isn't an EchoLedger sign-in code. In the console open Account → Devices → Sign in a device."
    }
}

/** What Ask is about: a project, one recording, or all of the person's own recordings (since 2.0.0-o). */
sealed interface AskScope {
    data class Project(val id: String) : AskScope

    data class Recording(val id: String) : AskScope

    data object Everywhere : AskScope
}

/** What Ask got back (P-089). */
sealed interface AskOutcome {
    data class Answer(val answer: com.echoledger.mobile.data.AskAnswerDto) : AskOutcome

    /** [offline]: the server could not be reached; [status] and [code]: the server's refusal; [words]: for people. */
    data class Failed(val offline: Boolean, val status: Int?, val code: String?, val words: String) : AskOutcome
}
