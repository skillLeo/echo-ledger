package com.echoledger.mobile.ui.v2.shell

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.MutableIntState
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.clearAndSetSemantics
import com.echoledger.mobile.R
import com.echoledger.mobile.calls.MissedFix
import com.echoledger.mobile.core.Readiness
import com.echoledger.mobile.data.isReadableBy
import com.echoledger.mobile.madad.after.AfterHost
import com.echoledger.mobile.madad.after.AfterTarget
import com.echoledger.mobile.madad.after.WhatNowComes
import com.echoledger.mobile.madad.after.rememberAfterKept
import com.echoledger.mobile.privilege.AppCallCapture
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.shortcuts.AppShortcuts
import com.echoledger.mobile.shortcuts.RecordTileOffer
import com.echoledger.mobile.shortcuts.RecordTileOfferSheet
import com.echoledger.mobile.translate.TranslateMode
import com.echoledger.mobile.ui.ActivityBadge
import com.echoledger.mobile.ui.LocalPeopleNames
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.PlaceNames
import com.echoledger.mobile.ui.v2.activity.ActivityActions
import com.echoledger.mobile.ui.v2.activity.V2ActivityScreen
import com.echoledger.mobile.ui.v2.ask.V2AskScreen
import com.echoledger.mobile.ui.v2.components.EchoBottomBar
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.EchoToastState
import com.echoledger.mobile.ui.v2.help.HelpSource
import com.echoledger.mobile.ui.v2.home.FirstDay
import com.echoledger.mobile.ui.v2.home.FirstDayState
import com.echoledger.mobile.ui.v2.home.FirstDayStore
import com.echoledger.mobile.ui.v2.home.FirstDayUi
import com.echoledger.mobile.ui.v2.home.HomeFacts
import com.echoledger.mobile.ui.v2.home.HomeModel
import com.echoledger.mobile.ui.v2.home.LibraryTop
import com.echoledger.mobile.ui.v2.home.LibraryTopActions
import com.echoledger.mobile.ui.v2.home.NeedsAction
import com.echoledger.mobile.ui.v2.home.NeedsBanner
import com.echoledger.mobile.ui.v2.home.V2LibraryTop
import com.echoledger.mobile.ui.v2.home.setupShowsCapture
import com.echoledger.mobile.ui.v2.library.LibraryExtras
import com.echoledger.mobile.ui.v2.library.SavedView
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.library.V2RecordingScreen
import com.echoledger.mobile.ui.v2.library.V2TrashScreen
import com.echoledger.mobile.ui.v2.live.LiveEntry
import com.echoledger.mobile.ui.v2.live.V2LiveTab
import com.echoledger.mobile.ui.v2.settings.V2SettingsScreen
import com.echoledger.mobile.ui.v2.setup.V2SetupHealthScreen
import com.echoledger.mobile.ui.v2.setup.rememberSetupFacts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.theme.systemEchoLanguage
import com.echoledger.mobile.ui.v2.workspace.V2WorkspaceScreen
import com.echoledger.mobile.ui.v2.workspace.V2WorkspacesScreen
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch

/** The one feedback system of the v2 screens: every message and Undo goes through this toast host. */
val LocalEchoToasts = staticCompositionLocalOf<EchoToastState> { error("No EchoToastState: draw v2 screens inside EchoV2Shell") }

/**
 * The destinations of the bottom bar (docs/PLAN_V2_PARITY.md section 2): Library · Projects · [Record] · Live · Ask, by
 * the contract's ids ([id]). With `sidebar_custom` the person picks up to four of them, Activity too ([BottomBar]).
 */
enum class V2Tab(val id: String) {
    Library("library"),
    Projects("projects"),
    Live("live"),
    Ask("ask"),
    Activity("activity");

    companion object {
        /** The bar as it is without `sidebar_custom`. */
        val Bar = listOf(Library, Projects, Live, Ask)

        fun of(id: String): V2Tab? = entries.firstOrNull { it.id == id }
    }
}

/** Where the shell is: a tab, or a page opened above the tabs. */
sealed interface V2Route {
    data object Tabs : V2Route
    data object Settings : V2Route

    /**
     * Settings opened at one page (a recording's "Check your key"); with [upgrade], the upgrade opens over it at that
     * plan (See plans beside a refusal for the plan).
     */
    data class SettingsPage(val page: String, val upgrade: String? = null) : V2Route
    data object ClassicSettings : V2Route
    data object Trash : V2Route
    data object Setup : V2Route
    data object Activity : V2Route
    data class ClassicPage(val id: String) : V2Route
    data class Live(val entry: LiveEntry) : V2Route

    /**
     * A recording; Back goes to [from] (the tabs, or the project page it was opened from); [atMs] plays from there.
     * [item] is one that is not in this phone's Library (a teammate's, from Shared with me).
     */
    data class Recording(
        val id: String,
        val from: V2Route = Tabs,
        val atMs: Long? = null,
        val item: com.echoledger.mobile.data.LibraryItem? = null,
        /** Opened on its Ask tab (a row's Ask about this recording, UX-23). */
        val ask: Boolean = false
    ) : V2Route
    data object Projects : V2Route

    /** A project; Back goes to [from] when it was opened there (My links), else up to its parent or the tabs. */
    data class Project(val id: String, val from: V2Route? = null) : V2Route
    data object ClassicProjects : V2Route

    /** A smart folder of Projects (No project, an app, Imported, Shared with me); Back goes to [from]. */
    data class Folder(val key: String, val from: V2Route = Tabs) : V2Route

    /**
     * Request files; Back goes to [from]. [startNew] opens New request link at once (Request files from a client), for
     * [projectId] when a project's page asked (UX-09).
     */
    data class Requests(val from: V2Route = Tabs, val startNew: Boolean = false, val projectId: String? = null) : V2Route

    /** Shared ▸ My links: every link the person made. */
    data object MyLinks : V2Route

    /** One submission through a request link (flag request_messages); Back goes to [from]. */
    data class Submission(val id: String, val from: V2Route = Tabs) : V2Route

    /** The submissions of project [clientId], or with no project (null: the Library's Submissions); Back goes to [from]. */
    data class Submissions(val clientId: String? = null, val from: V2Route = Tabs) : V2Route

    /** The page after a call, or the answer to one (flag md_page); Back goes to [from]. */
    data class AfterCall(val target: AfterTarget, val from: V2Route = Tabs) : V2Route
}

/** The page after a call that is open, or that Back leads to from [route]: a recording or a project opened from it. */
internal fun pageBehind(route: V2Route): AfterTarget? = generateSequence(route) {
    when (it) {
        is V2Route.Recording -> it.from
        is V2Route.Project -> it.from
        else -> null
    }
}.firstNotNullOfOrNull { (it as? V2Route.AfterCall)?.target }

/**
 * Whether the storage banner shows under [route]'s header (STO-C): on every new-design page; not on a classic page,
 * whose own screens show nothing of it.
 */
fun storageBannerOn(route: V2Route): Boolean = when (route) {
    V2Route.ClassicSettings, V2Route.ClassicProjects, is V2Route.ClassicPage -> false
    else -> true
}

/** A page an app shortcut asks the shell for (v2.1 UX-24): [target] is one of AppShortcuts' OPEN_*; [serial] counts the asks. */
@androidx.compose.runtime.Immutable
data class ShellOpen(val target: String? = null, val serial: Int = 0)

/**
 * The classic screens the shell shows where the v2 one is not on yet (each `ui_v2.*` flag switches one area). The
 * caller wraps them in the classic theme.
 */
class ClassicScreens(
    val home: @Composable () -> Unit,
    val library: @Composable () -> Unit,
    val live: @Composable () -> Unit,
    val ask: @Composable () -> Unit,
    val settings: @Composable (onBack: () -> Unit) -> Unit,
    val upgrade: () -> Unit,
    /** One classic settings page by its SettingsIndex id (SettingsScreen with openPage), for Settings v2. */
    val settingsPage: @Composable (page: String, onBack: () -> Unit) -> Unit = { _, onBack -> settings(onBack) },
    /** The classic setup screens, until `ui_v2.setup_health` is on. */
    val setup: @Composable (onBack: () -> Unit) -> Unit = { onBack -> settings(onBack) },
    /**
     * What a Live tab row opens: the existing Record, voice note, Live Translate, Dictation and Captions screens, and
     * Live Assist's start (prep, Start now) once the phone core has it. Defaults to the classic Live tab.
     */
    val liveEntry: @Composable (entry: LiveEntry, onBack: () -> Unit) -> Unit = { _, _ -> live() }
)

/**
 * The v2 shell (behind `ui_v2.shell`): Library · Projects · [● Record] · Live · Ask in the bottom bar (Library first,
 * docs/PLAN_V2_PARITY.md section 2), Settings from the avatar of every main screen, Activity from the bell in Library's
 * header, and one toast host for every message (the view model's messages included). Library and the recording page
 * are the v2 ones when `ui_v2.library` is on; every other area shows its classic screen until its own flag is on.
 * Record: a tap records a voice note now ([onRecordNow]; false when the microphone isn't allowed, and the voice page
 * then asks), a long press opens the Record sheet. [onReadyCheck] opens the Ready check (true: turn auto-record on).
 * Settings › Appearance's text size and app language apply here.
 */
@Composable
fun EchoV2Shell(
    vm: MainViewModel,
    flags: UiFlags,
    darkTheme: Boolean,
    classic: ClassicScreens,
    onSwitchToClassic: (Boolean) -> Unit,
    modifier: Modifier = Modifier,
    language: EchoLanguage = systemEchoLanguage(),
    /** The wall clock toast deadlines and delayed discards are on (tests give their own). */
    clock: () -> Long = System::currentTimeMillis,
    /** Help v2's guides, notes and support messages (the phone core's); without it Help stays the classic page. */
    help: HelpSource? = null,
    onRecordNow: () -> Boolean = { false },
    onReadyCheck: (turnOn: Boolean) -> Unit = {},
    /** Goes up by one each time Activity should open (the after-call card's title: rename it or pick a project there). */
    openActivity: Int = 0,
    /** Goes up by one each time the Library should open (the after-call card's Review). */
    openLibrary: Int = 0,
    /** The page an app shortcut asks for (v2.1 UX-24): Voice note, Live Assist's start, or the Library's search. */
    openShortcut: ShellOpen = ShellOpen(),
    /** A sheet the activity shows over the shell (the Ready check, an upgrade): the shell's own one-time sheets wait. */
    sheetOpen: Boolean = false,
    /** The page shown first (the tabs; tests open others). */
    startRoute: V2Route = V2Route.Tabs
) {
    val settings by vm.settings.collectAsState()
    val shown = AppLook.language(AppLook.choice(settings), language)
    EchoV2Theme(darkTheme = darkTheme, language = shown, phoneFont = settings.phoneFont, wallpaperColours = settings.dynamicColour) {
        AppLook.TextSize(settings.textSize) {
            val toasts = remember { EchoToastState(clock) }
            // The bottom bar's height (0 on a page without it): toasts sit just above it.
            val bar = remember { mutableIntStateOf(0) }
            CompositionLocalProvider(LocalEchoToasts provides toasts, LocalPeopleNames provides PlaceNames.isNew(flags.flags)) {
                MessagesToToasts(vm, toasts)
                CallLinesHost(toasts)
                Box(modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
                    ShellBody(
                        vm,
                        flags,
                        classic,
                        onSwitchToClassic,
                        help,
                        onRecordNow,
                        onReadyCheck,
                        clock,
                        openActivity,
                        openLibrary,
                        openShortcut,
                        sheetOpen,
                        bar,
                        startRoute
                    )
                    EchoToastHost(toasts, Modifier.align(Alignment.BottomCenter).aboveBar(bar.intValue))
                }
            }
        }
    }
}

/**
 * A v2 page shown outside the shell (a voice note shared from another app): the theme, the person's text size and
 * language, and the toast host, as the shell gives its pages.
 */
@Composable
fun EchoV2Frame(vm: MainViewModel, darkTheme: Boolean, language: EchoLanguage = systemEchoLanguage(), content: @Composable () -> Unit) {
    val settings by vm.settings.collectAsState()
    EchoV2Theme(
        darkTheme = darkTheme,
        language = AppLook.language(AppLook.choice(settings), language),
        phoneFont = settings.phoneFont,
        wallpaperColours = settings.dynamicColour
    ) {
        AppLook.TextSize(settings.textSize) {
            val toasts = remember { EchoToastState(System::currentTimeMillis) }
            CompositionLocalProvider(LocalEchoToasts provides toasts, LocalPeopleNames provides PlaceNames.isNew(settings.uiFlags)) {
                MessagesToToasts(vm, toasts)
                CallLinesHost(toasts)
                Box(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas).statusBarsPadding()) {
                    content()
                    EchoToastHost(toasts, Modifier.align(Alignment.BottomCenter).navigationBarsPadding())
                }
            }
        }
    }
}

/** Just above the bottom bar of [barPx] pixels; above the navigation bar on a page without it. */
@Composable
private fun Modifier.aboveBar(barPx: Int): Modifier =
    if (barPx > 0) padding(bottom = with(LocalDensity.current) { barPx.toDp() }) else navigationBarsPadding()

/** The view model's one-line messages ("Restored", "Offline …") become toasts, so there is one feedback system. */
@Composable
private fun MessagesToToasts(vm: MainViewModel, toasts: EchoToastState) {
    val message by vm.message.collectAsState()
    // Shown from a scope that outlives the effect: consuming the message restarts the effect.
    val scope = rememberCoroutineScope()
    val res = LocalContext.current.resources
    LaunchedEffect(message) {
        val text = message ?: return@LaunchedEffect
        vm.consumeMessage()
        scope.launch { toasts.show(VmMessages.localize(res, text)) }
    }
}

/** People & projects keeps who was open while a call is heard (md_people); with the flag off nothing is kept, as before. */
@Composable
private fun androidx.compose.runtime.saveable.SaveableStateHolder.KeepPeople(key: String, content: @Composable () -> Unit) =
    if (LocalPeopleNames.current) SaveableStateProvider(key, content) else content()

@Composable
private fun ShellBody(
    vm: MainViewModel,
    flags: UiFlags,
    classic: ClassicScreens,
    onSwitchToClassic: (Boolean) -> Unit,
    help: HelpSource?,
    onRecordNow: () -> Boolean,
    onReadyCheck: (Boolean) -> Unit,
    clock: () -> Long,
    openActivity: Int = 0,
    openLibrary: Int = 0,
    openShortcut: ShellOpen = ShellOpen(),
    sheetOpen: Boolean = false,
    /** Set to the bottom bar's height while it shows, 0 while it doesn't. */
    bar: MutableIntState = mutableIntStateOf(0),
    startRoute: V2Route = V2Route.Tabs
) {
    val text = v2Text
    val context = LocalContext.current
    var tab by rememberSaveable { mutableStateOf(V2Tab.Library) }
    // Whether the tab to open on is settled: by the person (the bar, More, a shortcut, a link in a page) or once by the
    // app as it opens (below). From then on only the person changes it.
    var tabSettled by rememberSaveable { mutableStateOf(false) }

    fun pick(to: V2Tab) {
        tab = to
        tabSettled = true
    }
    var route by remember { mutableStateOf(startRoute) }
    val afterKept = rememberAfterKept(pageBehind(route))
    LaunchedEffect(openActivity) { if (openActivity > 0) route = V2Route.Activity }
    LaunchedEffect(openLibrary) {
        if (openLibrary > 0) {
            route = V2Route.Tabs
            pick(V2Tab.Library)
        }
    }
    var libraryViews by remember { mutableStateOf(emptySet<SavedView>()) }
    val tabState = androidx.compose.runtime.saveable.rememberSaveableStateHolder()
    var reselected by remember { mutableIntStateOf(0) }
    var recordSheet by remember { mutableStateOf(false) }
    val library by vm.library.collectAsState()
    val settings by vm.settings.collectAsState()
    val pending by vm.pending.collectAsState()
    // The account's first day (PR-H06): kept on this phone per account, decided once that account's own sync has worked.
    val syncedAccount by vm.syncedAccount.collectAsState()
    val dayKey = FirstDay.account(settings.account?.server ?: settings.serverUrl, settings.account?.email)
    val dayStore = remember { FirstDayStore(context) }
    val dayState = remember(dayKey) { mutableStateOf(dayStore.get(dayKey)) }
    var firstDay by dayState
    val setDay: ((FirstDayState) -> FirstDayState) -> Unit = remember(dayState) {
        { change -> dayState.value = change(dayState.value).also { dayStore.save(dayKey, it) } }
    }
    val dayKeyNow by rememberUpdatedState(dayKey)
    val dayStateNow by rememberUpdatedState(dayState)
    LaunchedEffect(Unit) {
        FirstDay.coachWhenStarted(com.echoledger.mobile.assist.AssistHub.active, { dayKeyNow }, dayStore) { key ->
            if (key == dayKeyNow) dayStateNow.value = dayStore.get(key)
        }
    }
    // v2.1 UX-15: each opening of the app is counted once (not again on a rotation); from the second one, "Tap to record
    // · Hold for more" over Record, at most three times and never after the first long press.
    var openCounted by rememberSaveable { mutableStateOf(false) }
    var recordHint by rememberSaveable { mutableStateOf(false) }
    // The bar's tabs (2.0.0-cg): the person's own with sidebar_custom, then More; today's four without it.
    val customBar = BottomBar.on(flags)
    val barTabs = remember(customBar, settings.phoneTabs) {
        if (customBar) BottomBar.tabs(settings.phoneTabs).mapNotNull(V2Tab::of) else V2Tab.Bar
    }
    LaunchedEffect(customBar) { if (!customBar && tab == V2Tab.Activity) tab = V2Tab.Library }
    // With Library off the bar the app opens on the bar's first tab, not on a page that is not there. Decided once, as
    // soon as the phone's settings are read: a bar changed later (here or on another phone) never moves the person.
    LaunchedEffect(customBar, settings.paired) {
        if (!customBar || !settings.paired || tabSettled) return@LaunchedEffect
        if (tab == V2Tab.Library && V2Tab.Library !in barTabs) tab = barTabs.first()
        tabSettled = true
    }
    var moreOpen by remember { mutableStateOf(false) }
    // More's sheet belongs to the main screens: it closes when another page opens over them or the flag goes off.
    LaunchedEffect(route, customBar) { if (route != V2Route.Tabs || !customBar) moreOpen = false }
    var hintAsked by rememberSaveable { mutableStateOf(false) }
    // v2.1 UX-19: the avatar's tip comes next, once the Record hint is over, in a session the hint did not show in; it is
    // chosen once a session ([avatarAsked]) and counted once, when first drawn ([avatarTipCounted]).
    var avatarTip by rememberSaveable { mutableStateOf(false) }
    var avatarAsked by rememberSaveable { mutableStateOf(false) }
    var avatarTipCounted by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(Unit) {
        if (!openCounted) {
            openCounted = true
            vm.updateSettings { it.copy(appOpens = it.appOpens + 1) }
        }
    }
    LaunchedEffect(settings.appOpens) {
        // Not under What's New: the hint and the avatar's tip wait for the next opening.
        if (WhatsNew.due(settings)) return@LaunchedEffect
        if (!hintAsked && !avatarAsked && RecordHint.due(settings)) {
            hintAsked = true
            recordHint = true
            vm.updateSettings { it.copy(recordHintShows = it.recordHintShows + 1) }
        } else if (!avatarAsked && AvatarTip.due(settings, recordHintThisSession = hintAsked)) {
            avatarAsked = true
            avatarTip = true
        }
    }
    LaunchedEffect(recordHint) {
        if (recordHint) {
            kotlinx.coroutines.delay(RecordHint.SHOW_MS)
            recordHint = false
        }
    }
    val missed by vm.missed.collectAsState()
    // Only whether a recording runs: the elapsed time ticks every second, and only the strip above the bar reads it.
    val recording by remember { RecordingService.live.map { it.active }.distinctUntilChanged() }
        .collectAsState(RecordingService.live.value.active)
    // v2.1 UX-24: "Add the Record tile?" once, after the first recording finished on this phone (Android 13+); Add tile,
    // Not now and closing it all answer it.
    // v2.1 What's New: once after the update; closing it either way counts. Not over a recording or another sheet (the
    // Ready check, an upgrade): it waits, and a recording that starts closes it without counting it as seen.
    var whatsNew by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(settings.paired, settings.onboardingDone, settings.whatsNewSeen, recording, sheetOpen) {
        whatsNew = WhatsNew.due(settings) && !recording && !sheetOpen
    }
    if (whatsNew) {
        val items = WhatsNew.items(
            afterCallNotice = com.echoledger.mobile.calls.CallChoice.notifies(settings),
            library = flags.library,
            assist = flags.isOn(UiFlags.LIVE_ASSIST)
        )
        WhatsNewSheet(items) {
            whatsNew = false
            vm.updateSettings { it.copy(whatsNewSeen = WhatsNew.RELEASE) }
        }
    }
    var tileOffer by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(settings.recordedOnce, settings.recordTileAnswered, recording, settings.whatsNewSeen, sheetOpen) {
        // A recording that starts closes it, unanswered: it comes back once that one is over. It waits while What's New
        // is due, or another sheet is open (one sheet at a time).
        tileOffer = RecordTileOffer.due(settings, recording) && !WhatsNew.due(settings) && !sheetOpen
    }
    if (tileOffer) {
        fun answered() {
            tileOffer = false
            vm.updateSettings { it.copy(recordTileAnswered = true) }
        }
        RecordTileOfferSheet(
            onAdd = {
                answered()
                if (RecordTileOffer.canAsk()) RecordTileOffer.ask(context)
            },
            onLater = ::answered
        )
    }
    val translating by com.echoledger.mobile.translate.LiveTranslateService.state.collectAsState()
    val setup = rememberSetupFacts(vm, 0)
    val readiness = remember(setup) { Readiness.evaluate(setup.ready) }
    // The bell (UX-08): the server's one number plus the calls only this phone knows; read with the Activity list here,
    // again on every return, and after acting on an item.
    LaunchedEffect(Unit) { vm.activity() }
    androidx.lifecycle.compose.LifecycleEventEffect(androidx.lifecycle.Lifecycle.Event.ON_RESUME) { vm.refreshBadge() }
    val badgeFromServer by vm.badge.collectAsState()
    val activityItems by vm.activityItems.collectAsState()
    val bell = ActivityBadge.bell(badgeFromServer, activityItems, missed, pending, settings.account)
    // A project, Shared with me or request link opened in the app lands on the new pages while Projects is v2.
    val projectsTarget by vm.projectsTarget.collectAsState()
    LaunchedEffect(projectsTarget) {
        val t = projectsTarget ?: return@LaunchedEffect
        if (!flags.isOn(UiFlags.ASK)) return@LaunchedEffect
        route = when (t) {
            is com.echoledger.mobile.ui.ProjectsTarget.Project -> V2Route.Project(t.id)
            is com.echoledger.mobile.ui.ProjectsTarget.Folder -> V2Route.Folder(t.key)
            com.echoledger.mobile.ui.ProjectsTarget.Requests -> V2Route.Requests()
        }
        vm.openInProjects(null)
    }
    BackHandler(enabled = route != V2Route.Tabs) {
        route = when (val r = route) {
            V2Route.ClassicSettings -> V2Route.Settings
            is V2Route.Recording -> r.from
            is V2Route.Project -> r.from ?: V2Route.Projects
            is V2Route.Folder -> r.from
            is V2Route.Requests -> r.from
            is V2Route.Submission -> r.from
            is V2Route.Submissions -> r.from
            is V2Route.AfterCall -> r.from
            V2Route.ClassicProjects -> if (flags.isOn(UiFlags.ASK)) V2Route.Tabs else V2Route.Projects
            else -> V2Route.Tabs
        }
    }
    // The avatar on every main screen opens the account sheet (DES-08, UX-18), whose rows open these pages.
    val accountSheet = rememberAccountSheet(vm)
    // Opening the sheet is using what the avatar's tip points at: it never shows again (UX-19).
    LaunchedEffect(accountSheet.open) {
        if (accountSheet.open) {
            avatarTip = false
            if (!vm.settings.value.avatarTipDone) vm.updateSettings { it.copy(avatarTipDone = true) }
        }
    }
    val avatarTipUi = if (avatarTip && !recording && !accountSheet.open) {
        AvatarTipUi(
            onShown = {
                if (!avatarTipCounted) {
                    avatarTipCounted = true
                    vm.updateSettings { it.copy(avatarTipShows = it.avatarTipShows + 1) }
                }
            },
            onClose = {
                avatarTip = false
                vm.updateSettings { it.copy(avatarTipDone = true) }
            },
            onHide = { avatarTip = false }
        )
    } else {
        null
    }
    val account = accountSheet.entry(settings.account?.email, avatarTipUi)
    val accountRoutes = AccountSheetRoutes(
        // Profile on its own page with Settings v2; Sign-in & security (where Profile is) with classic Settings.
        onProfile = { route = V2Route.SettingsPage(if (flags.settings) "profile" else "account") },
        onPlan = { route = V2Route.SettingsPage("plan") },
        onSettings = { route = V2Route.Settings },
        onHelp = { route = V2Route.SettingsPage("help") }
    )
    fun open(entry: LiveEntry) {
        route = V2Route.Live(entry)
    }

    /**
     * A Live page the person picked (the New sheet, the Live tab): the icon's Voice note and Assist shortcuts are ranked
     * by these (v2.1 UX-24); not by the recording strip, nor the voice page opened when the microphone isn't allowed.
     */
    fun choose(entry: LiveEntry) {
        when (entry) {
            LiveEntry.VoiceNote -> AppShortcuts.reportUsed(context, AppShortcuts.VOICE_NOTE)
            LiveEntry.LiveAssist -> AppShortcuts.reportUsed(context, AppShortcuts.ASSIST)
            else -> Unit
        }
        open(entry)
    }
    // An app shortcut's page (v2.1 UX-24); Search opens over the Library.
    var searchAsked by remember { mutableIntStateOf(0) }
    // Search's "Ask about “…”": the words Ask starts from, until its field has them.
    var askStart by rememberSaveable { mutableStateOf<String?>(null) }

    // Activity's actions, on its page (Back to the tabs) and as a tab of the bar (no Back): a recording or a
    // submission opened from it comes back to [from].
    fun activityActions(from: V2Route, onBack: (() -> Unit)?) = ActivityActions(
        onOpenRecording = { id -> if (flags.library) route = V2Route.Recording(id, from = from) },
        onOpenSubmission = { id -> route = V2Route.Submission(id, from = from) },
        onFix = { fix ->
            when (fix) {
                MissedFix.TEST -> route = V2Route.Setup
                MissedFix.PLANS -> classic.upgrade()
                MissedFix.TURN_ON -> onReadyCheck(true)
                else -> onReadyCheck(false)
            }
        },
        onOpenUntranscribed = {
            libraryViews = setOf(SavedView.Untranscribed)
            pick(V2Tab.Library)
            route = V2Route.Tabs
        },
        onUnread = { vm.refreshBadge() },
        onBack = onBack,
        onOpenStorage = { route = V2Route.SettingsPage("storage") },
        onOpenPage = { page: String -> route = V2Route.AfterCall(AfterTarget.Page(page), from) }.takeIf { flags.isOn(UiFlags.CALL_PAGE) }
    )
    val askOn = flags.isOn(UiFlags.ASK)
    // A storage notification's Free up space (STO-C), over whatever is open.
    var freeUpAsked by remember { mutableIntStateOf(0) }
    // Needs action lines hidden with ×, each at its count: back when the count changes (kept while the app runs).
    var needsHidden by rememberSaveable { mutableStateOf(emptyMap<NeedsBanner.Kind, Int>()) }
    LaunchedEffect(openShortcut.serial) {
        when (openShortcut.target.takeIf { openShortcut.serial > 0 }) {
            com.echoledger.mobile.MainActivity.OPEN_STORAGE -> route = V2Route.SettingsPage("storage")

            com.echoledger.mobile.MainActivity.OPEN_FREE_UP -> freeUpAsked++

            AppShortcuts.OPEN_VOICE_NOTE -> route = V2Route.Live(LiveEntry.VoiceNote)

            // A pinned Assist outlives Live Assist being on for the person: then the Live tab.
            AppShortcuts.OPEN_ASSIST -> if (flags.isOn(UiFlags.LIVE_ASSIST)) {
                route = V2Route.Live(LiveEntry.LiveAssist)
            } else {
                route = V2Route.Tabs
                pick(V2Tab.Live)
            }

            AppShortcuts.OPEN_SEARCH -> {
                route = V2Route.Tabs
                pick(V2Tab.Library)
                searchAsked++
            }

            // A settings page, or a setting on its page ("settings:privacy.share": a floating window's Change); or Plan with
            // the upgrade at a plan ("upgrade:pro": See plans beside captions or a dictation the plan refused).
            else -> {
                val target = openShortcut.target?.takeIf { openShortcut.serial > 0 }
                val upgrade = com.echoledger.mobile.MainActivity.OPEN_UPGRADE_PREFIX
                val after = AfterTarget.of(target)
                when {
                    target == null -> Unit

                    after != null -> route = if (flags.isOn(UiFlags.CALL_PAGE)) V2Route.AfterCall(after) else V2Route.Tabs

                    target.startsWith(upgrade) -> route = V2Route.SettingsPage("plan", upgrade = target.removePrefix(upgrade))

                    target.startsWith(com.echoledger.mobile.MainActivity.OPEN_SETTINGS_PREFIX) ->
                        route = V2Route.SettingsPage(target.removePrefix(com.echoledger.mobile.MainActivity.OPEN_SETTINGS_PREFIX))
                }
            }
        }
    }
    val guard = remember { RecordTapGuard(clock) }

    /**
     * The centre button, as classic's: idle, it starts a voice note now (the voice page asks for the microphone when
     * it isn't allowed); recording, it stops. A second tap soon after one that acted is ignored, whatever the recording
     * did in between, so a double tap never starts and stops at once.
     */
    fun recordNow() {
        if (!guard.tap()) return
        if (!onRecordNow()) open(LiveEntry.VoiceNote)
    }
    fun arm(on: Boolean) {
        runCatching {
            context.startForegroundService(
                RecordingService.intent(context, if (on) RecordingService.ACTION_ARM else RecordingService.ACTION_DISARM)
            )
        }
    }
    if (recordSheet) {
        val lock = settings.plan.lockFor("live_translate")
        V2RecordSheet(
            RecordSheetState(
                liveAssist = flags.isOn(UiFlags.LIVE_ASSIST),
                liveTranslate = settings.plan.liveTranslate,
                translateLocked = lock?.badge?.takeIf { !settings.plan.liveTranslate },
                // STO-C: at urgent, and at full while calls are still recorded.
                storage = com.echoledger.mobile.net.StorageWatch.info.collectAsState().value?.let {
                    com.echoledger.mobile.net.StorageWatch.recordNote(context)
                }
            ),
            RecordSheetActions(
                onRecordNow = ::recordNow,
                onVoiceNote = { choose(LiveEntry.VoiceNote) },
                onImport = { open(LiveEntry.ImportAudio) },
                onLiveAssist = { choose(LiveEntry.LiveAssist) },
                onDictation = { open(LiveEntry.Dictation) },
                // Game and video translate, with their state: the Live tab.
                onTranslate = {
                    route = V2Route.Tabs
                    pick(V2Tab.Live)
                },
                onLocked = classic.upgrade
            ),
            onDismiss = { recordSheet = false }
        )
    }
    // "What now?" by itself after a call (md_page), only over the tabs with nothing else open.
    if (flags.isOn(UiFlags.CALL_PAGE)) {
        WhatNowComes(
            free = route == V2Route.Tabs && !sheetOpen && !whatsNew && !tileOffer && !recordSheet && !moreOpen && !recording
        ) { route = V2Route.AfterCall(it) }
    }
    // Storage (STO-C): its banner under the main screens' header, "Storage full" once a day, and Free up space anywhere.
    com.echoledger.mobile.ui.v2.storage.StorageHost(
        onGetMore = classic.upgrade,
        clock = clock,
        sheetsAllowed = !sheetOpen && !whatsNew && !tileOffer && !recording,
        openFreeUp = freeUpAsked
    ) {
        // More's dots on the main screens' top bars (sidebar_custom), with Activity's number while Activity is off the bar.
        // Said as the bell says it, "…, something failed" too, and red as the bell's.
        val activityNamed = bell.count.takeIf { it > 0 }?.let { n ->
            val counted = androidx.compose.ui.res.pluralStringResource(R.plurals.v2_nav_activity_n, n, n)
            if (bell.failed) stringResource(R.string.v2_nav_activity_failed, counted) else counted
        }
        val moreEntry = MoreEntry(
            count = if (V2Tab.Activity in barTabs) 0 else bell.count,
            countName = activityNamed?.let { stringResource(R.string.v2_bar_more_counted, it) },
            onOpen = { moreOpen = true },
            failed = bell.failed
        ).takeIf { customBar && route == V2Route.Tabs }
        Column(Modifier.fillMaxSize().statusBarsPadding()) {
            Box(Modifier.weight(1f).fillMaxWidth()) {
                CompositionLocalProvider(
                    LocalAccountEntry provides account,
                    LocalMoreEntry provides moreEntry,
                    LocalAvatarColour provides (settings.avatarColor ?: settings.account?.email?.let(::personColour)),
                    // The storage banner under the header of every new-design page (the classic ones draw their own).
                    com.echoledger.mobile.ui.v2.components.LocalHeaderBanner provides
                        com.echoledger.mobile.ui.v2.components.LocalHeaderBanner.current.takeIf { storageBannerOn(route) }
                ) {
                    when (val r = route) {
                        V2Route.Settings, is V2Route.SettingsPage -> {
                            val page = (r as? V2Route.SettingsPage)?.page
                            if (flags.settings) {
                                V2SettingsScreen(
                                    vm = vm,
                                    flags = flags,
                                    onSwitchToClassic = onSwitchToClassic,
                                    onUpgrade = classic.upgrade,
                                    openClassicPage = classic.settingsPage,
                                    setupPage = { highlight, back -> SetupPage(vm, flags, classic, highlight, back) },
                                    onBack = { route = V2Route.Tabs },
                                    help = help,
                                    initialPage = page,
                                    initialUpgrade = (r as? V2Route.SettingsPage)?.upgrade
                                )
                            } else if (page != null) {
                                classic.settingsPage(page) { route = V2Route.Tabs }
                            } else {
                                V2SettingsHome(
                                    vm = vm,
                                    flags = flags,
                                    onSwitchToClassic = onSwitchToClassic,
                                    onUpgrade = classic.upgrade,
                                    onAllSettings = { route = V2Route.ClassicSettings },
                                    onBack = { route = V2Route.Tabs }
                                )
                            }
                        }

                        V2Route.ClassicSettings -> classic.settings { route = V2Route.Settings }

                        V2Route.Setup -> SetupPage(vm, flags, classic, null) { route = V2Route.Tabs }

                        V2Route.Activity -> V2ActivityScreen(vm, activityActions(V2Route.Activity) { route = V2Route.Tabs })

                        is V2Route.ClassicPage -> classic.settingsPage(r.id) { route = V2Route.Tabs }

                        // Game and Watch translate on the new components; the other entries open their screens.
                        is V2Route.Live -> when (r.entry) {
                            LiveEntry.LiveTranslate, LiveEntry.WatchTranslate -> {
                                val game = r.entry == LiveEntry.LiveTranslate
                                com.echoledger.mobile.ui.v2.live.V2LiveTranslatePage(
                                    vm,
                                    if (game) TranslateMode.GAME else TranslateMode.WATCH,
                                    onBack = { route = V2Route.Tabs },
                                    onSetup = { route = V2Route.Setup },
                                    onSettings = { route = V2Route.SettingsPage(if (game) "games" else "videos") }
                                )
                            }

                            else -> classic.liveEntry(r.entry) { route = V2Route.Tabs }
                        }

                        V2Route.Projects -> tabState.KeepPeople("projects-page") {
                            V2WorkspacesScreen(
                                vm,
                                onOpen = { route = V2Route.Project(it) },
                                onFolder = { route = V2Route.Folder(it.key, from = V2Route.Projects) },
                                onRequests = { route = V2Route.Requests(from = V2Route.Projects) },
                                onBack = { route = V2Route.Tabs },
                                onRequestNew = { route = V2Route.Requests(from = V2Route.Projects, startNew = true) },
                                onSubmissions = { route = V2Route.Submissions(from = V2Route.Projects) },
                                onOpenShared = { item -> route = V2Route.Recording(item.id, from = V2Route.Projects, item = item) },
                                onRequestFor = { id -> route = V2Route.Requests(from = V2Route.Projects, projectId = id) },
                                onHear = { id, at -> route = V2Route.Recording(id, from = V2Route.Projects, atMs = at) }
                            )
                        }

                        V2Route.ClassicProjects -> classic.ask()

                        is V2Route.Folder -> {
                            val folder = com.echoledger.mobile.ui.SmartFolder.of(r.key)
                            if (folder == null) {
                                LaunchedEffect(r.key) { route = r.from }
                            } else {
                                com.echoledger.mobile.ui.v2.workspace.V2FolderPage(
                                    vm,
                                    folder,
                                    onBack = { route = r.from },
                                    onOpenRecording = { item -> route = V2Route.Recording(item.id, from = r, item = item) }
                                )
                            }
                        }

                        V2Route.MyLinks -> com.echoledger.mobile.ui.v2.workspace.V2MyLinksPage(
                            vm,
                            onBack = { route = V2Route.Tabs },
                            onOpenRecording = { id -> route = V2Route.Recording(id, from = V2Route.MyLinks) },
                            onOpenProject = { id -> route = V2Route.Project(id, from = V2Route.MyLinks) }
                        )

                        is V2Route.Requests -> com.echoledger.mobile.ui.v2.workspace.V2RequestsPage(
                            vm,
                            onBack = { route = r.from },
                            startNew = r.startNew,
                            projectId = r.projectId
                        )

                        is V2Route.Submissions -> com.echoledger.mobile.ui.v2.requests.V2SubmissionsPage(
                            vm,
                            r.clientId,
                            onBack = { route = r.from },
                            onOpen = { id -> route = V2Route.Submission(id, from = r) }
                        )

                        is V2Route.Submission -> com.echoledger.mobile.ui.v2.requests.V2SubmissionPage(
                            vm,
                            r.id,
                            onBack = { route = r.from },
                            onOpenRecording = { id -> route = V2Route.Recording(id, from = r) }
                        )

                        is V2Route.Project -> V2WorkspaceScreen(
                            vm,
                            r.id,
                            onBack = {
                                // An archived project's folder goes back to it too (UX-09: both lists are the projects).
                                val parent = (vm.clients.value + vm.archivedClients.value).firstOrNull { it.id == r.id }?.parentId
                                route = r.from ?: parent?.let { V2Route.Project(it) } ?: V2Route.Tabs
                            },
                            onOpenProject = { id -> route = id?.let { V2Route.Project(it) } ?: V2Route.Tabs },
                            onOpenRecording = { route = V2Route.Recording(it.id, from = r) },
                            onOpenAt = { id, at -> route = V2Route.Recording(id, from = r, atMs = at) },
                            onRequest = { id -> route = V2Route.Requests(from = r, projectId = id) },
                            onSubmissions = { id -> route = V2Route.Submissions(id, from = r) }
                        )

                        V2Route.Trash -> V2TrashScreen(vm, configKeepHours = settings.trashKeepHours, onBack = { route = V2Route.Tabs })

                        is V2Route.Recording -> {
                            val item = library.firstOrNull { it.id == r.id } ?: r.item
                            if (item == null) {
                                LaunchedEffect(r.id) { route = V2Route.Tabs }
                            } else {
                                V2RecordingScreen(
                                    vm,
                                    item,
                                    onBack = { route = r.from },
                                    startAtMs = r.atMs,
                                    startOnAsk = r.ask,
                                    onCaptureTest = { route = V2Route.Setup },
                                    onOpenSettings = { page -> route = V2Route.SettingsPage(page) },
                                    // Only for the person's own recordings: a teammate's is theirs to send.
                                    onSummary = { route = V2Route.AfterCall(AfterTarget.Call(item.id), from = r) }
                                        .takeIf { flags.isOn(UiFlags.CALL_PAGE) && r.item == null && item.client != null }
                                )
                            }
                        }

                        is V2Route.AfterCall -> AfterHost(
                            vm,
                            r.target,
                            onBack = { route = r.from },
                            onHear = { id, at -> route = V2Route.Recording(id, from = r, atMs = at) },
                            onProject = { id -> route = V2Route.Project(id, from = r) },
                            kept = afterKept
                        )

                        V2Route.Tabs -> when (tab) {
                            V2Tab.Library -> if (flags.library) {
                                val coachAvailable = flags.isOn(UiFlags.LIVE_ASSIST)
                                // As the computer's Home: "2 notifications need you", the ones Activity lists as needing action.
                                val needYou = remember(activityItems, missed) { ActivityBadge.notifications(activityItems, missed) }
                                val someoneElses = remember(pending, settings.reader) {
                                    pending.filterNot { it.isReadableBy(settings.reader) }.map { it.id }.toSet()
                                }
                                // Worked out again only when what it reads changes (not each second of a recording).
                                val facts = remember(
                                    readiness,
                                    setup,
                                    recording,
                                    library,
                                    pending,
                                    settings.transcriptionLanguage,
                                    firstDay,
                                    coachAvailable,
                                    needYou,
                                    someoneElses
                                ) {
                                    HomeFacts(
                                        chip = readiness.chip,
                                        callsPossible = setup.callsPossible,
                                        captureReady = setup.helperReady,
                                        micAllowed = setup.ready.capabilities.micPermission,
                                        notificationsAllowed = setup.ready.capabilities.notificationPermission,
                                        live = com.echoledger.mobile.recording.LiveRecording(active = recording),
                                        library = library,
                                        pending = pending,
                                        transcriptionLanguage = settings.transcriptionLanguage,
                                        syncing = false,
                                        hasSynced = true,
                                        offline = false,
                                        usedMinutes = null,
                                        monthlyMinutes = null,
                                        firstDay = FirstDay.input(firstDay, coachAvailable),
                                        noticesNeedingYou = needYou,
                                        someoneElses = someoneElses
                                    )
                                }
                                val home = remember(facts) { HomeModel.state(facts) }
                                val fresh = FirstDay.fresh(facts)
                                LaunchedEffect(dayKey, syncedAccount, fresh) {
                                    if (dayKey != null) setDay { FirstDay.decide(it, syncedAccount == dayKey, fresh) }
                                }
                                val badge = bell
                                val failedIds = home.needsAction.filterIsInstance<NeedsAction.FailedUploads>().flatMap { it.ids }
                                val extras = remember(
                                    home,
                                    readiness,
                                    badge,
                                    settings.setupCardHidden,
                                    failedIds,
                                    needsHidden,
                                    reselected,
                                    settings.serverNotices,
                                    settings.closedAnnouncements,
                                    searchAsked,
                                    firstDay,
                                    settings.plan.trialDaysLeft,
                                    settings.plan.trialOffer,
                                    askOn,
                                    barTabs
                                ) {
                                    LibraryExtras(
                                        // No bell while Activity is a tab of the bar: its number is there, and the tab opens it.
                                        actions = { if (V2Tab.Activity !in barTabs) ActivityBell(badge) { route = V2Route.Activity } },
                                        status = { CallsChip(readiness.chip, { onReadyCheck(false) }) },
                                        top = {
                                            V2LibraryTop(
                                                home.checklist,
                                                settings.setupCardHidden,
                                                LibraryTop.banner(
                                                    readiness.chip,
                                                    home.needsAction,
                                                    setupShowsCapture(home.checklist, settings.setupCardHidden),
                                                    readiness.problems.firstOrNull { it.blocking }?.key,
                                                    hidden = needsHidden
                                                ),
                                                LibraryTopActions(
                                                    onSetup = { route = V2Route.Setup },
                                                    onAllow = { route = V2Route.Setup },
                                                    onRecord = ::recordNow,
                                                    onChooseLanguage = { route = V2Route.SettingsPage("language") },
                                                    onHideSetup = { vm.updateSettings { it.copy(setupCardHidden = true) } },
                                                    onFix = { onReadyCheck(false) },
                                                    onReview = { route = V2Route.Activity },
                                                    // Classic's Retry: each upload that failed, sent again.
                                                    onRetryUploads = { failedIds.forEach(vm::retryUpload) },
                                                    onUpdate = { openUpdate(context, vm, settings.serverNotices.appUpdate?.url) },
                                                    onCloseAnnouncement = { vm.closeAnnouncement(it) },
                                                    onPrivacy = {
                                                        route = V2Route.SettingsPage(com.echoledger.mobile.ui.v2.components.SHARE_SETTING)
                                                    },
                                                    onClosePrivateCalls = { vm.updateSettings { it.copy(privateCallsNotice = false) } },
                                                    onHideNeeds = { b -> needsHidden = needsHidden + (b.kind to b.count) }
                                                ),
                                                server = com.echoledger.mobile.core.ServerBanners.of(
                                                    settings.serverNotices,
                                                    settings.closedAnnouncements
                                                ),
                                                firstDay = FirstDayUi(
                                                    firstDay,
                                                    onUseCase = { use -> setDay { it.copy(useCase = use) } },
                                                    onSkip = { setDay { it.copy(skipped = true) } },
                                                    onSampleSeen = { setDay { it.copy(sample = true) } },
                                                    // Done once a Live Assist session really starts (the watcher above).
                                                    onCoach = { choose(LiveEntry.LiveAssist) }
                                                ).takeIf { firstDay.eligible == true },
                                                trialDays = settings.plan.trialDaysLeft,
                                                onPlans = { route = V2Route.SettingsPage("plan") },
                                                trialOffer = settings.plan.trialOffer,
                                                onStartTrial = { openTrial(context, settings.serverUrl) },
                                                privateCallsNotice = settings.privateCallsNotice && settings.accountPrivateCalls != null
                                            )
                                        },
                                        scrollToTop = reselected,
                                        openSearch = searchAsked,
                                        onAsk = if (askOn) {
                                            { words ->
                                                askStart = words
                                                pick(V2Tab.Ask)
                                            }
                                        } else {
                                            null
                                        }
                                    )
                                }
                                SideEffect { ShellStats.libraryCompositions++ }
                                // Library keeps where it was (its view, filters, tab and search) while a recording is open.
                                tabState.SaveableStateProvider(V2Tab.Library.name) {
                                    V2LibraryScreen(
                                        vm = vm,
                                        initials = account.initials,
                                        onOpen = { route = V2Route.Recording(it.id) },
                                        onTrash = { route = V2Route.Trash },
                                        onAccount = account.onOpen,
                                        initialViews = libraryViews,
                                        onOpenAt = { item, at -> route = V2Route.Recording(item.id, atMs = at) },
                                        onAsk = { route = V2Route.Recording(it.id, ask = true) },
                                        extras = extras,
                                        onSharedWithMe = { route = V2Route.Folder(com.echoledger.mobile.ui.SmartFolder.SHARED.key) },
                                        onRequests = { route = V2Route.Requests() },
                                        onMyLinks = { route = V2Route.MyLinks },
                                        onReviewWaiting = { route = V2Route.Activity }
                                    )
                                }
                            } else {
                                Column(Modifier.fillMaxSize()) {
                                    // Without v2 Library the bell and the avatar still lead to Activity and to the account
                                    // sheet (whose Settings has Switch back to classic).
                                    androidx.compose.foundation.layout.Row(
                                        Modifier.fillMaxWidth().padding(
                                            horizontal = com.echoledger.mobile.ui.v2.tokens.EchoTokens.Space.s4
                                        ),
                                        horizontalArrangement = androidx.compose.foundation.layout.Arrangement.End,
                                        verticalAlignment = Alignment.CenterVertically
                                    ) {
                                        if (V2Tab.Activity !in barTabs) ActivityBell(bell) { route = V2Route.Activity }
                                        AccountButton(counted = false)
                                    }
                                    Box(Modifier.weight(1f).fillMaxWidth()) { classic.library() }
                                }
                            }

                            V2Tab.Projects -> if (flags.isOn(UiFlags.ASK)) {
                                tabState.KeepPeople(V2Tab.Projects.name) {
                                    V2WorkspacesScreen(
                                        vm,
                                        onOpen = { route = V2Route.Project(it) },
                                        onFolder = { route = V2Route.Folder(it.key) },
                                        onRequests = { route = V2Route.Requests() },
                                        onBack = null,
                                        onRequestNew = { route = V2Route.Requests(startNew = true) },
                                        onSubmissions = { route = V2Route.Submissions() },
                                        onOpenShared = { item -> route = V2Route.Recording(item.id, item = item) },
                                        onRequestFor = { id -> route = V2Route.Requests(projectId = id) },
                                        onHear = { id, at -> route = V2Route.Recording(id, atMs = at) }
                                    )
                                }
                            } else {
                                ClassicWithMore { classic.ask() }
                            }

                            V2Tab.Live -> if (flags.isOn(UiFlags.LIVE)) {
                                // Live Assist only for this person's flag, and only for sessions on this phone (no viewer role).
                                V2LiveTab(
                                    liveAssist = flags.isOn(UiFlags.LIVE_ASSIST),
                                    liveTranslate = true,
                                    onOpen = ::choose,
                                    status = liveStatus(setup.ready.capabilities, settings.autoRecordArmed, translating, ::arm),
                                    // The recording notice, asked once on a phone whose build records calls.
                                    notice = if (
                                        com.echoledger.mobile.core.RecordingNotice.asks(settings, setup.ready.capabilities.helperInBuild)
                                    ) {
                                        com.echoledger.mobile.ui.v2.live.RecordingNoticeAsk { remind ->
                                            vm.updateSettings { com.echoledger.mobile.core.RecordingNotice.answer(it, remind) }
                                        }
                                    } else {
                                        null
                                    }
                                )
                            } else {
                                ClassicWithMore { classic.live() }
                            }

                            V2Tab.Ask -> if (flags.isOn(UiFlags.ASK)) {
                                // A citation opens its recording at that moment (the v2 page with ui_v2.library, else Library).
                                V2AskScreen(vm, onOpenAt = { id, at ->
                                    if (flags.library) route = V2Route.Recording(id, atMs = at) else pick(V2Tab.Library)
                                }, onOpenFile = { route = V2Route.Project(it) }, start = askStart, onStarted = { askStart = null })
                            } else {
                                ClassicWithMore { classic.ask() }
                            }

                            // A tab only with sidebar_custom (the person put it on the bar, or opened it from More).
                            V2Tab.Activity -> V2ActivityScreen(vm, activityActions(V2Route.Tabs, null), scrollToTop = reselected)
                        }
                    }
                    AccountSheetHost(accountSheet, vm, accountRoutes)
                }
            }
            if (route != V2Route.Tabs) SideEffect { bar.intValue = 0 }
            if (route == V2Route.Tabs) {
                Column(Modifier.onSizeChanged { bar.intValue = it.height }) {
                    // While recording: the time and Stop above the bar, as classic's strip; a tap opens the voice page.
                    if (recording) RecordingStrip(onStop = ::recordNow, onOpen = { open(LiveEntry.VoiceNote) })
                    if (recordHint && !recording) RecordHintBubble { recordHint = false }
                    val tabWords = barWords()
                    val tabLabels = barLabels()
                    val counted = activityNamed
                    EchoBottomBar(
                        destinations = barTabs.map { t ->
                            barDestination(t, tabLabels, tabWords).let { d ->
                                if (t == V2Tab.Activity && counted != null) {
                                    d.copy(badge = bell.count, badgeName = counted, badgeFailed = bell.failed)
                                } else {
                                    d
                                }
                            }
                        },
                        // A tab opened from More is not on the bar: none is lit then.
                        selectedKey = tab.name,
                        onSelect = { key -> pick(V2Tab.valueOf(key)) },
                        onReselect = { reselected++ },
                        // The Record button in the middle, between the tabs' halves (More is the top bar's dots).
                        centreAt = (barTabs.size + 1) / 2,
                        centre = {
                            EchoRecordButton(recording, onTap = ::recordNow, onLongPress = {
                                recordHint = false
                                if (!settings.recordHintDone) vm.updateSettings { it.copy(recordHintDone = true) }
                                recordSheet = true
                            })
                        }
                    )
                    if (moreOpen && customBar) {
                        BottomBarMoreSheet(
                            more = BottomBar.more(barTabs.map { it.id }).mapNotNull(V2Tab::of),
                            words = tabWords,
                            activity = counted?.let { BarCount(bell.count, it, bell.failed) },
                            onOpen = { t ->
                                moreOpen = false
                                pick(t)
                            },
                            // Settings › Bottom bar is a page of the new Settings only.
                            onEdit = {
                                moreOpen = false
                                route = V2Route.SettingsPage(BottomBar.PAGE)
                            }.takeIf { flags.settings },
                            onDismiss = { moreOpen = false }
                        )
                    }
                }
            }
        }
    }
}

/**
 * Keeps the centre button from acting twice: after a tap that acted, further taps are ignored for [holdMs], whatever
 * the recording does meanwhile (the service shows a start within a few hundred milliseconds), so a double tap never
 * starts and stops at once.
 */
class RecordTapGuard(private val clock: () -> Long, private val holdMs: Long = 600) {
    private var actedAt: Long? = null

    /** Whether this tap may act. */
    fun tap(): Boolean {
        val now = clock()
        actedAt?.let { if (now - it < holdMs) return false }
        actedAt = now
        return true
    }
}

/** How often the shell drew Library (tests: a recording's ticking clock must not redraw it). */
@androidx.annotation.VisibleForTesting
internal object ShellStats {
    var libraryCompositions = 0
}

/** Settings › Setup & health: the v2 wizard and checks with `ui_v2.setup_health`, else the classic setup. */
@Composable
private fun SetupPage(vm: MainViewModel, flags: UiFlags, classic: ClassicScreens, highlight: String?, onBack: () -> Unit) {
    var classicSetup by remember { mutableStateOf(!flags.isOn(UiFlags.SETUP_HEALTH)) }
    if (classicSetup) {
        // Sign-in and the test call live on the classic setup screens until their own v2 pages exist.
        classic.setup { if (flags.isOn(UiFlags.SETUP_HEALTH)) classicSetup = false else onBack() }
    } else {
        V2SetupHealthScreen(vm, highlight, onClassicSetup = { classicSetup = true }, onBack = onBack)
    }
}

/**
 * The website's trial page on this phone's server, in the browser (2.0.0-bt): the person signs in there if needed and
 * passes its check; the plan is read again when the app comes back to the front.
 */
internal fun openTrial(context: android.content.Context, serverUrl: String?) {
    val page = com.echoledger.mobile.core.PlanState.trialPage(serverUrl) ?: return
    runCatching {
        context.startActivity(
            android.content.Intent(android.content.Intent.ACTION_VIEW, android.net.Uri.parse(page))
                .addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK)
        )
    }
}

/**
 * A server banner's Update, as classic does it: the website build updates itself from the server; the store build opens
 * the page the server names.
 */
internal fun openUpdate(context: android.content.Context, vm: com.echoledger.mobile.ui.MainViewModel, url: String?) {
    if (com.echoledger.mobile.BuildConfig.CAPTURE_HELPER || url.isNullOrBlank()) {
        vm.checkForUpdates()
    } else {
        runCatching {
            context.startActivity(
                android.content.Intent(android.content.Intent.ACTION_VIEW, android.net.Uri.parse(url))
                    .addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK)
            )
        }
    }
}

/** The Record hint (v2.1 UX-15): from the second opening of the app, at most three times, never after a long press. */
internal object RecordHint {
    const val SHOWS = 3
    const val SHOW_MS = 8_000L

    fun due(s: com.echoledger.mobile.data.AppSettings): Boolean = s.appOpens >= 2 && !s.recordHintDone && s.recordHintShows < SHOWS
}

/** "Tap to record · Hold for more", centred over Record; a tap closes it. */
@Composable
private fun RecordHintBubble(onClose: () -> Unit) {
    val c = EchoV2.colors
    // With TalkBack on, a tap is a double tap and a long press a double tap and hold: the hint says so in its words.
    val context = LocalContext.current
    val talkBack = remember {
        context.getSystemService(android.view.accessibility.AccessibilityManager::class.java)?.isTouchExplorationEnabled == true
    }
    val words = stringResource(if (talkBack) R.string.v2_rs_hint_talkback else R.string.v2_rs_hint)
    // Said once, never a place for TalkBack's focus: a double tap then always lands on Record, not on the hint.
    val view = androidx.compose.ui.platform.LocalView.current
    LaunchedEffect(words) { if (talkBack) view.announceForAccessibility(words) }
    Box(Modifier.fillMaxWidth(), contentAlignment = Alignment.Center) {
        androidx.compose.material3.Surface(
            onClick = onClose,
            modifier = Modifier
                .padding(bottom = com.echoledger.mobile.ui.v2.tokens.EchoTokens.Space.s8)
                .clearAndSetSemantics { this[RecordHintText] = words },
            shape = androidx.compose.foundation.shape.RoundedCornerShape(
                com.echoledger.mobile.ui.v2.tokens.EchoTokens.Component.menuRadius
            ),
            color = c.textPrimary,
            contentColor = c.bgSurface,
            shadowElevation = com.echoledger.mobile.ui.v2.tokens.EchoTokens.Elevation.floating
        ) {
            androidx.compose.material3.Text(
                words,
                style = EchoV2.type.meta,
                modifier = Modifier.padding(
                    horizontal = com.echoledger.mobile.ui.v2.tokens.EchoTokens.Space.s12,
                    vertical = com.echoledger.mobile.ui.v2.tokens.EchoTokens.Space.s8
                )
            )
        }
    }
}

/** The Record hint's words (tests read them here; TalkBack hears them once, announced, and never focuses the hint). */
internal val RecordHintText = androidx.compose.ui.semantics.SemanticsPropertyKey<String>("RecordHintText")

/** What the Live tab says of the calls and Live Translate (they left the New sheet, v2.1 UX-15). */
@Composable
private fun liveStatus(
    caps: com.echoledger.mobile.privilege.Capabilities,
    armed: Boolean,
    translating: com.echoledger.mobile.translate.TranslateMode?,
    onArm: (Boolean) -> Unit
): com.echoledger.mobile.ui.v2.live.LiveStatus {
    val context = LocalContext.current
    val calls = stringResource(
        when (caps.appCalls) {
            AppCallCapture.NOT_IN_THIS_BUILD -> R.string.v2_rs_calls_web
            AppCallCapture.NONE -> R.string.v2_rs_calls_android
            AppCallCapture.NEEDS_HELPER, AppCallCapture.VOICE_ONLY_NEEDS_HELPER -> R.string.v2_rs_calls_setup
            AppCallCapture.VOICE_ONLY -> R.string.v2_rs_calls_voice
            AppCallCapture.BOTH_SIDES -> if (armed) R.string.v2_rs_calls_armed else R.string.v2_rs_calls_ready
        }
    )
    val on = stringResource(R.string.v2_rs_on)
    val off = stringResource(R.string.v2_rs_off)
    val blocked = com.echoledger.mobile.translate.TranslateStatus.blocked(context)
    return com.echoledger.mobile.ui.v2.live.LiveStatus(
        armed = armed,
        canArm = caps.canCaptureCalls,
        calls = calls,
        onArm = onArm,
        game = if (translating == com.echoledger.mobile.translate.TranslateMode.GAME) {
            stringResource(R.string.v2_rs_game_status, on)
        } else {
            blocked ?: stringResource(R.string.v2_rs_game_status, off)
        },
        watch = if (translating == com.echoledger.mobile.translate.TranslateMode.WATCH) {
            stringResource(R.string.v2_rs_watch_status, on)
        } else {
            blocked ?: stringResource(R.string.v2_rs_watch_status, off)
        }
    )
}

/**
 * A classic screen on a main tab (its new one not on yet): More's dots above it with `sidebar_custom`, so the tabs off
 * the bar stay in reach from it too; as before without.
 */
@Composable
private fun ClassicWithMore(content: @Composable () -> Unit) {
    if (LocalMoreEntry.current == null) return content()
    Column(Modifier.fillMaxSize()) {
        androidx.compose.foundation.layout.Row(
            Modifier.fillMaxWidth().padding(horizontal = com.echoledger.mobile.ui.v2.tokens.EchoTokens.Space.s4),
            horizontalArrangement = androidx.compose.foundation.layout.Arrangement.End,
            verticalAlignment = Alignment.CenterVertically
        ) {
            MoreTabsButton()
        }
        Box(Modifier.weight(1f).fillMaxWidth()) { content() }
    }
}
