package com.echoledger.mobile.ui.v2.settings

import android.content.res.Resources
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.progressBarRangeInfo
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.core.SettingsIndex
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.phoneFacts
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.components.EchoEmptyState
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSearchField
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.help.HelpSource
import com.echoledger.mobile.ui.v2.help.V2HelpScreen
import com.echoledger.mobile.ui.v2.shell.ProfileCardSlot
import com.echoledger.mobile.ui.v2.shell.ProfileState
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.shell.profileOf
import com.echoledger.mobile.ui.v2.shell.v2Text
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.launch

/** One search result: the setting, its words in the screen's language and where it lives ("Appearance › Theme"). */
data class SettingHit(val item: SettingsIndex.Item, val title: String, val path: String)

/** Settings v2's search over every individual setting. Pure apart from the resources it reads words from. */
object SettingsSearch {
    fun itemTitle(res: Resources, item: SettingsIndex.Item): String = SettingsTree.itemTitles[item.id]?.let(res::getString) ?: item.title

    fun pageTitle(res: Resources, page: String): String = SettingsTree.pageTitles[page]?.let(res::getString) ?: page

    private fun path(res: Resources, item: SettingsIndex.Item): String {
        val page = pageTitle(res, item.page)
        val goal = SettingsTree.goalOf(item.page)?.let { res.getString(it.title) } ?: return page
        return if (page == goal) goal else res.getString(R.string.v2_set_path, goal, page)
    }

    /** The Help answers matching [query] ([SettingsHelp]), each opening a setting v2 shows (signed out, none of Profile's). */
    fun help(res: Resources, query: String, signedIn: Boolean = true): List<HelpHit> =
        SettingsHelp.search(res, query, items().filter { signedIn || it.page != "profile" }.associateBy { it.id })

    /** Every setting v2 shows: the index's (minus the hidden ones, the moved ones at their v2 home) and v2's own. */
    fun items(): List<SettingsIndex.Item> = SettingsIndex.items
        .filter { it.id !in SettingsTree.hiddenItems && SettingsTree.goalOf(it.page) != null }
        .map { item -> SettingsTree.movedItems[item.id]?.let { item.copy(page = it) } ?: item } + SettingsTree.extraItems

    /**
     * The settings matching [query]: the index's own ranking (English and Roman Urdu words), then any whose title in
     * the screen's language contains the query (Urdu), then v2's own by their words. Nothing for a blank query; signed
     * out ([signedIn] false), nothing of Profile's, as there is no profile to open; a setting behind a server flag only
     * while [isOn] says that flag is on (Bottom bar with `sidebar_custom`, [SettingsIndex.flagged]); Labels' is found
     * only signed in too, as Settings offers it ([labelsOffered]).
     */
    fun search(res: Resources, query: String, signedIn: Boolean = true, isOn: (String) -> Boolean = { false }): List<SettingHit> {
        val q = query.trim()
        if (q.isEmpty()) return emptyList()
        val own = SettingsTree.extraItems + SettingsTree.labelItems
        val shown = (items() + SettingsTree.labelItems)
            .filter { (signedIn || it.page !in setOf("profile", LABELS_PAGE)) && SettingsIndex.shown(it, isOn) }
            .associateBy { it.id }
        val ranked = SettingsIndex.search(q, isOn).map { it.item.id }.filter { it in shown }
        // In the screen's language, by a setting's title or its page's ("اسٹوریج" finds Storage's settings).
        val localized = shown.values.filter {
            itemTitle(res, it).contains(q, ignoreCase = true) || pageTitle(res, it.page).contains(q, ignoreCase = true)
        }.map { it.id }
        val words = q.lowercase().split(' ').filter { it.isNotBlank() }
        val extra = own.filter { it.id in shown }.filter { item ->
            words.all { w -> "${item.title} ${item.keywords}".lowercase().contains(w) }
        }.map { it.id }
        return (ranked + localized + extra).distinct().map { id ->
            shown.getValue(id).let { SettingHit(it, itemTitle(res, it), path(res, it)) }
        }
    }
}

/** What the person is looking at inside Settings v2. */
sealed interface SettingsRoute {
    data object Root : SettingsRoute

    /**
     * A group's page (UX-11, two levels): its pages as titled sections. [highlight] is a setting a search opened (lit
     * and scrolled to), [target] a page of the group to scroll to (Check your key opens Transcription at the key).
     */
    data class Group(val goal: SettingsGoal, val highlight: String? = null, val target: String? = null) : SettingsRoute

    /** A page on its own, under its group (Help, or a page with no group's page): Back goes to its group. */
    data class Page(val id: String, val highlight: String? = null) : SettingsRoute
}

/** Where Settings opens for a page asked for from elsewhere: its group's page at that page, else the page itself. */
fun routeFor(page: String, highlight: String? = null): SettingsRoute {
    val goal = SettingsTree.goalOf(page) ?: return SettingsRoute.Page(page, highlight)
    if (page == "help") return SettingsRoute.Page(page, highlight)
    // A page opens its group at its section; a setting a search found also lights itself and scrolls on to it once it
    // is drawn (Storage's after it loads). Account & plan's sections load in turn, so there only the setting scrolls.
    val target = page.takeIf { highlight == null || goal != SettingsGoal.Account }
    return SettingsRoute.Group(goal, highlight, target)
}

/**
 * Settings v2 (behind `ui_v2.settings`), in two levels (UX-11): the profile card at the top, search that reaches every
 * individual setting and jumps to it, the nine goals of docs/v2/IA.md as one row each, and Sign out. A goal's page has
 * its pages as titled sections ([SettingsTree.goals]); Help and the account's own pages open under it. The pages of
 * [SettingsTree.nativePages] are v2 pages; the others open their classic page ([openClassicPage]) with the same
 * settings and actions. Nothing here changes the view model: choices go through [MainViewModel.updateSettings].
 */
@Composable
fun V2SettingsScreen(
    vm: MainViewModel,
    flags: UiFlags,
    onSwitchToClassic: (Boolean) -> Unit,
    onUpgrade: () -> Unit,
    openClassicPage: @Composable (page: String, onBack: () -> Unit) -> Unit,
    setupPage: @Composable (highlight: String?, onBack: () -> Unit) -> Unit,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    /** Help v2's source (the phone core's); without one, Help opens its classic page. */
    help: HelpSource? = null,
    /** A page to open at once (a recording's "Check your key" opens Transcription at the key). */
    initialPage: String? = null,
    /** The upgrade to open at once over [initialPage], at this plan's key (See plans beside a refusal for the plan). */
    initialUpgrade: String? = null
) {
    val settings by vm.settings.collectAsState()
    // A page asked for from elsewhere (a recording's Check your key): Back from it leaves Settings for where it was asked.
    val asked = remember(initialPage) {
        initialPage?.let { com.echoledger.mobile.core.SettingsIndex.opening(it) }?.let { (page, setting) -> routeFor(page, setting) }
    }
    var route by remember(initialPage) { mutableStateOf(asked ?: SettingsRoute.Root) }
    var profile by remember { mutableStateOf<ProfileState>(ProfileState.Loading) }
    var attempt by remember { mutableIntStateOf(0) }
    var confirmSignOut by remember { mutableStateOf(false) }
    // The upgrade flow (choose, pay, promo code, receipt, status), over whichever page opened it.
    var flow by remember(initialPage, initialUpgrade) {
        mutableStateOf(com.echoledger.mobile.net.CaptionTokens.planKey(initialUpgrade)?.let { com.echoledger.mobile.ui.FlowStart(it) })
    }
    // The account as last read: read again each time Settings opens or its card is retried, so a choice made on another
    // device (Keep recordings for) shows here.
    var lastAccount by remember { mutableStateOf<com.echoledger.mobile.data.AccountDto?>(null) }
    val scope = androidx.compose.runtime.rememberCoroutineScope()
    LaunchedEffect(attempt) {
        profile = ProfileState.Loading
        val account = vm.accountQuietly()?.also { lastAccount = it }
        val storage = vm.storage()
        profile =
            if (account == null && storage == null) ProfileState.Error else ProfileState.Ready(profileOf(account, storage, settings.plan))
    }
    // The pages a link inside a page was followed from (Calls & meetings › Setup & health), latest last: Back returns there.
    val trail = remember(initialPage) { mutableStateListOf<SettingsRoute>() }
    // Back after a link returns to the page it was on; from a page, its group's page; from a group's page, Settings; from
    // the page asked for, out of Settings.
    val up: () -> Unit = {
        val r = route
        when {
            trail.isNotEmpty() -> route = trail.removeAt(trail.lastIndex)

            r == asked -> onBack()

            r is SettingsRoute.Page -> route = SettingsTree.goalOf(r.id)?.let { SettingsRoute.Group(it, target = r.id) }
                ?: SettingsRoute.Root

            else -> route = SettingsRoute.Root
        }
    }
    androidx.activity.compose.BackHandler(enabled = route != SettingsRoute.Root) { up() }
    // The upgrade flow in the new design (plans, payment details, promo code, receipt, status) over the page that opened it.
    flow?.let { start ->
        com.echoledger.mobile.ui.v2.plan.V2UpgradeFlow(vm, start.planKey, start.feature, start.step, given = settings.plan) { flow = null }
        return
    }
    val open: (String, String?) -> Unit = { page, highlight -> route = routeFor(page, highlight) }
    // A link inside a page: Back comes back to that page.
    val follow: (String, String?) -> Unit = { page, highlight ->
        trail.add(route)
        route = routeFor(page, highlight)
    }
    val accountCalls = com.echoledger.mobile.ui.v2.account.accountActions()
    val data = DataActions(
        account = { vm.account() },
        startExport = { proof -> accountCalls.startExport(proof) },
        exportStatus = { vm.exportStatus(it) },
        signOutEverywhere = { vm.signOutEverywhere() },
        deleteAccount = { password, code -> accountCalls.deleteAccount(password, code) }
    )

    @Composable
    fun page(id: String, highlight: String?, back: () -> Unit) {
        when (id) {
            "appearance" -> AppearancePage(
                settings,
                vm::updateSettings,
                flags,
                onSwitchToClassic,
                highlight,
                back,
                onAccountLanguage = { vm.setAccountLanguage(it) },
                onBottomBar = { follow(com.echoledger.mobile.ui.v2.shell.BottomBar.PAGE, null) }.takeIf {
                    com.echoledger.mobile.ui.v2.shell.BottomBar.on(flags)
                }
            )

            com.echoledger.mobile.ui.v2.shell.BottomBar.PAGE -> BottomBarPage(settings.phoneTabs.orEmpty(), vm::choosePhoneTabs, back)

            "notifications" -> NotificationsPage(settings, vm::updateSettings, highlight, back)

            "captions" -> CaptionsPage(settings, vm::updateSettings, highlight, back)

            "plan" -> PlanPage(
                settings.plan,
                highlight,
                back,
                onOpenKey = { follow("key", null) },
                onFlow = { flow = it },
                cancelRequest = { id -> vm.cancelUpgradeRequest(id).error },
                loadRequest = { vm.loadUpgradeRequest() },
                cancelChange = { vm.cancelPlanChange() },
                // On Account & plan this month's minutes are the bar above it and the devices Devices' own count.
                elsewhere = if (LocalSettingsSection.current.inGroup) shownElsewhere(settings) else emptySet()
            )

            "games" -> GamesPage(settings, vm::updateSettings, highlight, back)

            "videos" -> VideosPage(settings, vm::updateSettings, highlight, back)

            "mic" -> {
                val helper by vm.helper.collectAsState()
                val live by com.echoledger.mobile.recording.RecordingService.live.collectAsState()
                MicPage(
                    settings,
                    vm::updateSettings,
                    highlight,
                    back,
                    helperConnected = helper.connected,
                    recording = live.active,
                    onSetup = { follow(SettingsTree.SETUP, null) }
                )
            }

            "voice" -> {
                val context = androidx.compose.ui.platform.LocalContext.current
                VoicePage(
                    settings,
                    vm::updateSettings,
                    remember {
                        com.echoledger.mobile.dictation.DictationHistory.of(context)
                    },
                    highlight,
                    back
                )
            }

            SettingsTree.SETUP -> setupPage(highlight, back)

            "calls" -> CallsPage(settings, vm::updateSettings, highlight, back, onSetup = { follow(SettingsTree.SETUP, null) })

            "language" -> LanguagePage(vm, settings, highlight, back)

            "words" -> WordsPage(vm, settings, highlight, back)

            "key" -> KeyPage(vm, settings.plan, highlight, back)

            "devices" -> DevicesPage(highlight, back, limit = settings.plan.limits["devices"]?.limit)

            // labels_v2: Restore default labels, as the computer's Settings › Labels.
            LABELS_PAGE -> LabelsPage(restore = { vm.addDefaultLabels() }, onBack = back)

            "about" -> {
                val update by vm.updateStatus.collectAsState()
                AboutPage(
                    settings,
                    update,
                    AboutActions(
                        check = { vm.checkForUpdates() },
                        install = { vm.installUpdate(it) },
                        exportTo = { vm.exportSettingsTo(it) },
                        importFrom = { vm.importSettingsFrom(it) }
                    ),
                    highlight,
                    onSetup = { follow(SettingsTree.SETUP, null) },
                    onBack = back
                )
            }

            "lock" -> AppLockPage(settings, vm::updateSettings, { vm.setWidgetHideTitles(it) }, highlight, back)

            // Your data (Export my data, Delete my account) is part of Privacy & data's page, as on the computer.
            "privacy" -> PrivacyPage(
                settings,
                vm::updateSettings,
                highlight,
                { p -> follow(p, null) },
                back,
                // Signed out there is no account's data: nothing in its place.
                yourData = if (LocalSettingsSection.current.inGroup) {
                    { if (settings.serverUrl != null) YourDataPage(data, settings.serverUrl, highlight, onBack = back, everywhere = false) }
                } else {
                    null
                },
                onPrivateCalls = vm::setPrivateCalls,
                // Help's guide on screen-share privacy (it comes from the server, so only where Help is).
                onLearnMore = if (help != null) {
                    { follow("help", HELP_PRIVACY) }
                } else {
                    null
                }
            )

            "storage" -> {
                // STO-C: read again as the page opens; the shell's Free up space and Get more storage.
                val context = LocalContext.current
                LaunchedEffect(Unit) {
                    kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) {
                        runCatching { com.echoledger.mobile.net.StorageWatch.refresh(context) }
                    }
                }
                val storage by com.echoledger.mobile.net.StorageWatch.info.collectAsState()
                val pending by vm.pending.collectAsState()
                val held = remember(pending) {
                    pending.filter { it.state == com.echoledger.mobile.core.StorageRules.HELD }
                        .let { com.echoledger.mobile.ui.v2.storage.HeldSummary(it.size, it.sumOf { r -> r.plainSize }) }
                }
                val actions = com.echoledger.mobile.ui.v2.storage.LocalStorageActions.current
                // The page says all the banner would, with the same two buttons: no banner over it.
                androidx.compose.runtime.CompositionLocalProvider(com.echoledger.mobile.ui.v2.components.LocalHeaderBanner provides null) {
                    StoragePage(
                        load = { vm.storage() },
                        planStorage = settings.plan.limits["storage_bytes"],
                        keepHours = settings.trashKeepHours,
                        highlight = highlight,
                        onBack = back,
                        storage = storage,
                        held = held,
                        onFreeUp = actions?.freeUp,
                        onGetMore = actions?.getMore ?: onUpgrade,
                        // Change plan: Plan & usage, where the plans are; Back comes back to Storage.
                        onChangePlan = { follow("plan", null) }.takeIf {
                            com.echoledger.mobile.ui.v2.storage.canChangePlan(
                                settings.plan,
                                settings.serverUrl != null
                            )
                        },
                        loadAddons = {
                            kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) {
                                (context.applicationContext as com.echoledger.mobile.EchoLedgerApp).graph.api()?.storageAddons()
                            }
                        },
                        // Keep recordings for and What to delete (RET-01), the account's own choice.
                        retention = lastAccount?.retention?.takeIf { settings.serverUrl != null },
                        plan = settings.plan,
                        onRetention = { saved ->
                            lastAccount = lastAccount?.copy(retention = saved)
                            // The card's "cleaned up after N days" is the storage's: read it again, the card kept in place meanwhile.
                            scope.launch {
                                val fresh = vm.storage()
                                profile = ProfileState.Ready(profileOf(lastAccount, fresh, settings.plan))
                                // The Storage row's "kept N days" is the storage answer's: read it again too.
                                kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) {
                                    runCatching { com.echoledger.mobile.net.StorageWatch.refresh(context, resume = false) }
                                }
                            }
                        },
                        onLocked = { flow = it }
                    )
                }
            }

            // Help v2 (guides, what's new, contact support) and its phone check; without Help's source, the phone check.
            // In About & help it is one row that opens it.
            "help" -> if (LocalSettingsSection.current.inGroup) {
                HelpSection { route = SettingsRoute.Page("help") }
            } else {
                val toSetup = { follow(SettingsTree.SETUP, null) }
                if (help != null) {
                    HelpPage(
                        vm,
                        help,
                        toSetup,
                        back,
                        lit = highlight == "help.check",
                        guide = HELP_PRIVACY_GUIDE.takeIf {
                            highlight ==
                                HELP_PRIVACY
                        }
                    )
                } else {
                    PhoneCheck(vm, toSetup, back)
                }
            }

            else -> openClassicPage(id, back)
        }
    }

    when (val r = route) {
        is SettingsRoute.Page -> page(r.id, r.highlight, up)

        is SettingsRoute.Group -> when (r.goal) {
            // Setup & health is one page with its own frame (its checks and the capture helper).
            SettingsGoal.Setup -> setupPage(r.highlight, up)

            // Storage is one page, on its own with its bar (no banner over it: it says all the banner would).
            SettingsGoal.Storage -> page("storage", r.highlight, up)

            SettingsGoal.Account -> com.echoledger.mobile.ui.v2.account.AccountAndPlanPage(
                title = stringResource(r.goal.title),
                serverUrl = settings.serverUrl,
                signedIn = settings.serverUrl != null,
                highlight = r.highlight,
                target = r.target,
                onBack = up,
                modifier = modifier,
                onSignedOut = vm.signedOutByServer(settings.signIns),
                plan = {
                    AccountPlanSection(settings, r.target) { page("plan", r.highlight, up) }
                },
                // Sign out everywhere is Sign-in & security's, as on the computer.
                everywhere = { SignOutEverywhere(data, lit = r.highlight == "account.everywhere") },
                signInLit = r.highlight == "account.signin",
                devices = { page("devices", r.highlight, up) },
                planState = settings.plan,
                forms = settings.uiFlags[UiFlags.CALL_WINDOW] == true
            )

            else -> SettingsGroupPage(
                r.goal,
                SettingsTree.goals.first { it.first == r.goal }.second,
                target = r.target,
                onBack = up,
                modifier = modifier
            ) { id -> page(id, r.highlight, up) }
        }

        SettingsRoute.Root -> V2SettingsRoot(
            settings = settings,
            profile = profile,
            signedIn = settings.serverUrl != null,
            onUpgrade = onUpgrade,
            onRetryProfile = { attempt++ },
            onOpen = open,
            onSignOut = { confirmSignOut = true },
            onBack = onBack,
            modifier = modifier,
            flags = flags,
            onRequest = { step -> flow = com.echoledger.mobile.ui.FlowStart(settings.plan.upgrade?.plan, step = step) },
            onOpenGroup = { goal -> route = SettingsRoute.Group(goal) }
        )
    }
    if (confirmSignOut) {
        SignOutDialog(
            onConfirm = {
                confirmSignOut = false
                vm.unpair()
            },
            onDismiss = { confirmSignOut = false }
        )
    }
}

/**
 * Account & plan's Plan & usage section: this month's minutes first, as a plain bar (Home's usage meter,
 * docs/PLAN_V2_PARITY.md section 2; this page is where they live, so a tap would lead nowhere new), then [planPage],
 * the plan's own page drawn in the section.
 */
@Composable
fun AccountPlanSection(settings: AppSettings, target: String?, planPage: @Composable () -> Unit) {
    val used = settings.plan.usedMinutes
    if (used != null) {
        SettingsSectionTitle(stringResource(R.string.v2_set_page_plan), Modifier.broughtIntoViewIf(target == "plan"))
        EchoGroupCard { UsageMeter(used, settings.plan.monthlyMinutes) }
    }
    // With the minutes above it, the plan's page goes on under the same title.
    androidx.compose.runtime.CompositionLocalProvider(
        LocalSettingsSection provides LocalSettingsSection.current.copy(titles = used == null && LocalSettingsSection.current.titles)
    ) { planPage() }
}

/**
 * The plan's limits Account & plan shows elsewhere than on the plan's page: this month's minutes as the bar above it,
 * and the devices as Devices' count.
 */
fun shownElsewhere(settings: AppSettings): Set<String> =
    setOfNotNull("monthly_minutes".takeIf { settings.plan.usedMinutes != null }, "devices".takeIf { settings.serverUrl != null })

/** About & help's Help: one row, no title over it (as on the computer), that opens Help (guides, what's new, support, the phone check). */
@Composable
private fun HelpSection(onOpen: () -> Unit) {
    EchoGroupCard(Modifier.padding(top = EchoTokens.Space.s16)) {
        EchoSettingRow(
            stringResource(R.string.v2_set_page_help),
            subtitle = stringResource(R.string.v2_set_help_row_sub),
            icon = SettingsTree.pageIcons["help"],
            onClick = onOpen
        )
    }
}

/** "Sign out?" before signing out, from Settings and from the account sheet. */
@Composable
fun SignOutDialog(onConfirm: () -> Unit, onDismiss: () -> Unit) {
    EchoDialog(
        title = stringResource(R.string.v2_set_sign_out_title),
        text = stringResource(R.string.v2_set_sign_out_body),
        confirmLabel = stringResource(R.string.v2_set_sign_out),
        onConfirm = onConfirm,
        dismissLabel = v2Text.cancel,
        onDismiss = onDismiss,
        destructive = true
    )
}

/**
 * Privacy & data's Learn more: Help opened at the user guide's section on screen-share privacy on the phone ("5b.
 * Screen-share privacy on the phone"; its id on the server is the heading's slug without its number; one the server
 * doesn't have says so, with Back).
 */
internal const val HELP_PRIVACY = "help.privacy"
internal const val HELP_PRIVACY_GUIDE = "screen-share-privacy-on-the-phone"

/**
 * Where a goal stands, as a row of WhatsApp's or Instagram's settings says it: Auto-record on, the language of new
 * recordings, Captions on, App lock off, Quiet 22:00–07:00, the theme and the app's language, the plan (Pro plan), the
 * version.
 * Null keeps the line that says what is inside (Storage has its own line; Setup & health opens its checks).
 */
@Composable
internal fun goalValue(goal: SettingsGoal, settings: AppSettings, signedIn: Boolean): String? = when (goal) {
    SettingsGoal.Recording -> stringResource(
        if (settings.autoRecordArmed) R.string.v2_set_value_autorecord_on else R.string.v2_set_value_autorecord_off
    )

    SettingsGoal.Transcription -> languageWords(com.echoledger.mobile.core.Languages.canonical(settings.transcriptionLanguage))

    SettingsGoal.Live -> stringResource(
        if (settings.captionsEnabled) R.string.v2_set_value_captions_on else R.string.v2_set_value_captions_off
    )

    SettingsGoal.Privacy -> stringResource(if (settings.appLockEnabled) R.string.v2_set_value_lock_on else R.string.v2_set_value_lock_off)

    SettingsGoal.Notifications -> when {
        !settings.activityNotifications -> stringResource(R.string.v2_set_value_off)
        settings.quietHours -> stringResource(R.string.v2_set_value_quiet, settings.quietFrom, settings.quietTo)
        else -> stringResource(R.string.v2_set_value_on)
    }

    SettingsGoal.Appearance -> {
        val theme = stringResource(
            when (settings.themeMode) {
                "light" -> R.string.v2_set_value_theme_light
                "dark" -> R.string.v2_set_value_theme_dark
                else -> R.string.v2_set_value_theme_system
            }
        )
        // The language the app speaks now: the account's when signed in, else the person's choice, else the phone's.
        val urdu = when (com.echoledger.mobile.ui.v2.shell.AppLook.choice(settings)) {
            "ur" -> true
            "en" -> false
            else -> androidx.compose.ui.platform.LocalConfiguration.current.locales[0].language == "ur"
        }
        theme + SETTINGS_VALUE_GAP + stringResource(if (urdu) R.string.v2_set_language_ur else R.string.v2_set_language_en)
    }

    // The plan by the server's name, as the profile card names it ("Pro plan", never its badge's capitals); while the
    // server has named none yet, no plan (the row says what is inside), never a guessed one.
    SettingsGoal.Account -> if (signedIn) {
        val plan = settings.plan
        val name = plan.name?.takeIf { it.isNotBlank() }
            ?: plan.key?.takeIf { it.isNotBlank() }?.let { com.echoledger.mobile.core.PlanState.planName(it) }
        name?.let { stringResource(R.string.v2_set_value_plan, it) }
    } else {
        stringResource(R.string.v2_set_value_signed_out)
    }

    SettingsGoal.About -> stringResource(R.string.v2_ab_version, com.echoledger.mobile.BuildConfig.VERSION_NAME)

    SettingsGoal.Storage, SettingsGoal.Setup -> null
}

/** Between two values on one row ("Dark theme · English"). */
private const val SETTINGS_VALUE_GAP = " · "

/** The root of Settings v2 without the view model (tests and screenshots). */
@Composable
fun V2SettingsRoot(
    settings: AppSettings,
    profile: ProfileState,
    signedIn: Boolean,
    onUpgrade: () -> Unit,
    onRetryProfile: () -> Unit,
    onOpen: (page: String, highlight: String?) -> Unit,
    onSignOut: () -> Unit,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    initialQuery: String = "",
    /** The server's flags: search finds a setting behind one only while it is on (Bottom bar with `sidebar_custom`). */
    flags: UiFlags = UiFlags.Off,
    /** The line under the card opens the upgrade flow at a request's step (add the receipt, pay, its status). */
    onRequest: (com.echoledger.mobile.ui.FlowStep) -> Unit = {},
    /** A goal's row opens its page (UX-11, two levels); by default its first page's. */
    onOpenGroup: (SettingsGoal) -> Unit = { goal ->
        SettingsTree.goals.first { it.first == goal }.second.firstOrNull()?.let { onOpen(it, null) }
    }
) {
    val c = EchoV2.colors
    val context = LocalContext.current
    val res = context.resources
    var query by rememberSaveable { mutableStateOf(initialQuery) }
    val hits = remember(query, res, signedIn, flags) { SettingsSearch.search(res, query, signedIn, flags::isOn) }
    val helpHits = remember(query, res, signedIn) { SettingsSearch.help(res, query, signedIn) }
    val storage by com.echoledger.mobile.net.StorageWatch.info.collectAsState()
    val storageLine = com.echoledger.mobile.ui.v2.storage.storageRowLine(res, storage, (profile as? ProfileState.Ready)?.profile)
    Column(modifier.fillMaxSize().background(c.bgCanvas)) {
        EchoTopBar(v2Text.settings, onBack = onBack)
        LazyColumn(Modifier.weight(1f)) {
            item {
                EchoSearchField(
                    query,
                    { query = it },
                    stringResource(R.string.v2_set_search_settings),
                    Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
                )
            }
            if (query.isNotBlank()) {
                if (hits.isEmpty() && helpHits.isEmpty()) {
                    item {
                        EchoEmptyState(
                            stringResource(R.string.v2_set_no_settings_title, query.trim()),
                            stringResource(R.string.v2_set_no_settings_body),
                            icon = EchoIcons.Search
                        )
                    }
                }
                items(hits, key = { it.item.id }) { hit ->
                    EchoSettingRow(hit.title, subtitle = hit.path, onClick = { onOpen(hit.item.page, hit.item.id) })
                }
                // Help answers apart from the settings, as on the computer: the question, its first sentence; a tap opens
                // the setting it is about.
                if (helpHits.isNotEmpty()) {
                    item(key = "h-help") { EchoSectionHeader(stringResource(R.string.v2_set_help_answers)) }
                    items(helpHits, key = { it.answer.id }) { hit ->
                        EchoSettingRow(
                            hit.question,
                            subtitle = hit.line,
                            icon = EchoIcons.Help,
                            onClick = { onOpen(hit.item.page, hit.item.id) }
                        )
                    }
                }
                return@LazyColumn
            }
            // This month's minutes show once: as the bar in Account & plan when the plan has them, else on the card.
            item {
                ProfileCardSlot(
                    // The meter follows the plan as it is now (the entitlements can arrive after the account).
                    (profile as? ProfileState.Ready)?.let {
                        ProfileState.Ready(it.profile.copy(meter = com.echoledger.mobile.ui.v2.shell.ProfileMeters.of(settings.plan)))
                    } ?: profile,
                    onUpgrade,
                    onRetryProfile,
                    // This month's minutes show once: as the bar in Account & plan when the plan has them, else here.
                    showMinutes = settings.plan.usedMinutes == null,
                    upgrade = com.echoledger.mobile.ui.v2.shell.upgradeLook(settings.plan, signedIn),
                    // The card opens Profile (UX-11), the first section of Account & plan.
                    onOpenProfile = { onOpen("profile", null) }.takeIf { signedIn },
                    trial = settings.plan.trialOffer?.takeIf { signedIn }?.let { offer ->
                        offer to { com.echoledger.mobile.ui.v2.shell.openTrial(context, settings.serverUrl) }
                    }
                )
            }
            // One line under the card while something needs the person (classic's), each opening what it is about.
            item {
                StateLine(
                    settings,
                    (profile as? ProfileState.Ready)?.profile?.deletesAt,
                    onOpenPlan = { onOpen("plan", null) },
                    onOpenKey = { onOpen("key", null) },
                    onRequest = onRequest
                )
            }
            // UX-11, two levels: one row for each goal (its icon, name and what is inside), all in one rounded group.
            item(key = "groups") {
                EchoGroupCard(Modifier.padding(top = EchoTokens.Space.s16)) {
                    SettingsTree.goals.forEach { (goal, _) ->
                        // Storage's line is the storage now, in the level's colour (its icon stays as the others').
                        val line = storageLine.takeIf { goal == SettingsGoal.Storage }
                        EchoSettingRow(
                            stringResource(goal.title),
                            subtitle = line?.text ?: goalValue(goal, settings, signedIn) ?: stringResource(goal.description),
                            icon = goal.icon,
                            onClick = { onOpenGroup(goal) },
                            subtitleColor = when (line?.tone) {
                                com.echoledger.mobile.ui.v2.storage.StorageRowTone.WARNING -> c.warning
                                com.echoledger.mobile.ui.v2.storage.StorageRowTone.DANGER -> c.danger
                                else -> null
                            }
                        )
                        // labels_v2: Labels right after Appearance, as on the computer.
                        if (goal == SettingsGoal.Appearance && labelsOffered(settings, signedIn)) LabelsRow { onOpen(LABELS_PAGE, null) }
                    }
                }
            }
            if (signedIn) {
                item(key = "sign-out") {
                    EchoGroupCard(Modifier.padding(top = EchoTokens.Space.s24, bottom = EchoTokens.Space.s24)) {
                        EchoSettingRow(stringResource(R.string.v2_set_sign_out), icon = EchoIcons.SignOut, onClick = onSignOut)
                    }
                }
            }
        }
    }
}

/** The minutes meter's icon (a gauge), never Plan & usage's. */
val UsageMeterIcon: androidx.compose.ui.graphics.vector.ImageVector get() = EchoIcons.Usage

/** This month's minutes left ("180 of 300 minutes left") with a bar of the used ones; [onClick], if given, opens where they are counted. */
@Composable
fun UsageMeter(used: Long, monthly: Long?, onClick: (() -> Unit)? = null) {
    val c = EchoV2.colors
    val words = monthly?.let { stringResource(R.string.v2_set_usage_left, (it - used).coerceAtLeast(0).toInt(), it.toInt()) }
        ?: stringResource(R.string.v2_set_usage_unlimited, used.toInt())
    EchoSettingRow(
        stringResource(R.string.v2_set_usage_title),
        subtitle = words,
        // Its own icon: Plan & usage beside it has the plan's (v2.1 UX-16, no two rows share one).
        icon = UsageMeterIcon,
        onClick = onClick
    )
    monthly?.takeIf { it > 0 }?.let { limit ->
        val share = (used.toFloat() / limit).coerceIn(0f, 1f)
        androidx.compose.foundation.layout.Box(
            Modifier
                .padding(
                    start = EchoTokens.Layout.pagePaddingMobile + EchoTokens.Icon.lg + EchoTokens.Space.s16,
                    end = EchoTokens.Layout.pagePaddingMobile
                )
                .fillMaxWidth()
                .height(EchoTokens.Space.s4)
                .background(c.bgSubtle, androidx.compose.foundation.shape.RoundedCornerShape(EchoTokens.Radius.full))
                // Read as a progress bar ("70 percent"), with the words on the row above.
                .semantics {
                    progressBarRangeInfo = androidx.compose.ui.semantics.ProgressBarRangeInfo(share, 0f..1f)
                    contentDescription = words
                }
        ) {
            androidx.compose.foundation.layout.Box(
                Modifier
                    .fillMaxWidth(share)
                    .height(EchoTokens.Space.s4)
                    .background(
                        if (share >=
                            0.9f
                        ) {
                            c.warning
                        } else {
                            c.accent
                        },
                        androidx.compose.foundation.shape.RoundedCornerShape(EchoTokens.Radius.full)
                    )
            )
        }
    }
}

@Composable
private fun HelpPage(vm: MainViewModel, help: HelpSource, onSetup: () -> Unit, onBack: () -> Unit, lit: Boolean, guide: String? = null) {
    var phoneCheck by remember { mutableStateOf(false) }
    if (phoneCheck) {
        androidx.activity.compose.BackHandler { phoneCheck = false }
        PhoneCheck(vm, onSetup) { phoneCheck = false }
    } else {
        // A search for the device check lights its row (Help's own page, its guides above it).
        V2HelpScreen(help, onPhoneCheck = { phoneCheck = true }, onBack = onBack, phoneCheckLit = lit, startGuide = guide)
    }
}

/** The phone check with the view model's calls; the audio probe is the engineering builds' own sheet. */
@Composable
private fun PhoneCheck(vm: MainViewModel, onSetup: () -> Unit, onBack: () -> Unit) {
    val settings by vm.settings.collectAsState()
    val helper by vm.helper.collectAsState()
    PhoneCheckPage(
        PhoneCheckActions(
            facts = { context -> context.phoneFacts(helper.connected, settings) },
            diagnostics = { vm.captureDiagnostics() },
            send = { facts, rows -> vm.sendDeviceReport(facts, rows) },
            signedIn = settings.paired
        ),
        onSetup = onSetup,
        onBack = onBack,
        audioProbe = { dismiss -> com.echoledger.mobile.ui.AudioProbeSheet(vm, helperReady = helper.connected, onDismiss = dismiss) }
    )
}
