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
import com.echoledger.mobile.BuildConfig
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

/** One search result: the setting, its words in the screen's language and where it lives ("Appearance › Theme"). */
data class SettingHit(val item: SettingsIndex.Item, val title: String, val path: String)

/** Settings v2's search over every individual setting. Pure apart from the resources it reads words from. */
object SettingsSearch {
    fun itemTitle(res: Resources, item: SettingsIndex.Item): String = SettingsTree.itemTitles[item.id]?.let(res::getString) ?: item.title

    fun pageTitle(res: Resources, page: String): String = SettingsTree.pageTitles[page]?.let(res::getString) ?: page

    private fun path(res: Resources, item: SettingsIndex.Item): String {
        val goal = SettingsTree.goalOf(item.page)?.let { res.getString(it.title) }.orEmpty()
        val page = pageTitle(res, item.page)
        return if (page == goal) goal else res.getString(R.string.v2_set_path, goal, page)
    }

    /** Every setting v2 shows: the index's (minus the hidden ones) and v2's own. */
    fun items(): List<SettingsIndex.Item> =
        SettingsIndex.items.filter { it.id !in SettingsTree.hiddenItems && SettingsTree.goalOf(it.page) != null } + SettingsTree.extraItems

    /**
     * The settings matching [query]: the index's own ranking (English and Roman Urdu words), then any whose title in
     * the screen's language contains the query (Urdu), then v2's own by their words. Nothing for a blank query.
     */
    fun search(res: Resources, query: String): List<SettingHit> {
        val q = query.trim()
        if (q.isEmpty()) return emptyList()
        val shown = items().associateBy { it.id }
        val ranked = SettingsIndex.search(q).map { it.item.id }.filter { it in shown }
        val localized = shown.values.filter { itemTitle(res, it).contains(q, ignoreCase = true) }.map { it.id }
        val words = q.lowercase().split(' ').filter { it.isNotBlank() }
        val extra = SettingsTree.extraItems.filter { item ->
            words.all { w -> "${item.title} ${item.keywords}".lowercase().contains(w) }
        }.map { it.id }
        return (ranked + localized + extra).distinct().map { id ->
            shown.getValue(id).let { SettingHit(it, itemTitle(res, it), path(res, it)) }
        }
    }
}

/** A page's value on its root row, in the screen's language; null for pages that show none. */
fun pageValue(res: Resources, page: String, s: AppSettings, voiceKeyboard: Boolean = false): String? = when (page) {
    "appearance" -> res.getString(
        when (s.themeMode) {
            "light" -> R.string.v2_set_value_light
            "dark" -> R.string.v2_set_value_dark
            else -> R.string.v2_set_value_system
        }
    )

    "notifications" -> when {
        !s.activityNotifications -> res.getString(R.string.v2_set_value_off)
        s.quietHours -> res.getString(R.string.v2_set_value_quiet, s.quietFrom, s.quietTo)
        else -> res.getString(R.string.v2_set_value_on)
    }

    "lock" -> res.getString(if (s.appLockEnabled) R.string.v2_set_value_on else R.string.v2_set_value_off)

    // The values classic's Settings list shows (SettingsScreens.pageValue), from the same settings, in the screen's language.
    "mic" -> res.getString(if (s.micSource == "mic") R.string.v2_set_value_raw_mic else R.string.v2_set_value_automatic)

    // v2.1 UX-16: the real setting, never an instruction ("Tap to start"): whether the voice keyboard is on.
    "voice" -> res.getString(if (voiceKeyboard) R.string.v2_set_value_keyboard_on else R.string.v2_set_value_keyboard_off)

    "key" -> res.getString(if (s.plan.transcriptionKey?.set == true) R.string.v2_set_value_added else R.string.v2_set_value_not_added)

    // Not in the plan: the plan's badge, as classic's tag.
    "games" -> s.plan.lockFor("live_translate")?.badge
        ?: s.liveTranslate.game.games.size.takeIf { it > 0 }?.let { res.getQuantityString(R.plurals.v2_set_value_games, it, it) }
        ?: res.getString(R.string.v2_set_value_not_set_up)

    "videos" -> s.plan.lockFor("live_translate")?.badge
        ?: s.liveTranslate.watch.apps.size.takeIf { it > 0 }?.let { res.getQuantityString(R.plurals.v2_set_value_apps, it, it) }
        ?: res.getString(R.string.v2_set_value_not_set_up)

    "plan" -> s.plan.displayName.takeIf { s.plan.name != null || s.plan.key != null }

    "captions" -> res.getString(if (s.captionsEnabled) R.string.v2_set_value_on else R.string.v2_set_value_off)

    "language" -> if (s.transcriptionLanguage ==
        null
    ) {
        res.getString(R.string.v2_set_value_automatic)
    } else {
        s.transcriptionLanguage.uppercase()
    }

    "about" -> BuildConfig.VERSION_NAME

    else -> null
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
    // Profile is the first section of Account & plan.
    val id = if (page == "profile") "account" else page
    val goal = SettingsTree.goalOf(id) ?: return SettingsRoute.Page(page, highlight)
    if (id == "help") return SettingsRoute.Page(id, highlight)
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
    initialPage: String? = null
) {
    val settings by vm.settings.collectAsState()
    var route by remember(initialPage) { mutableStateOf(initialPage?.let { routeFor(it) } ?: SettingsRoute.Root) }
    var profile by remember { mutableStateOf<ProfileState>(ProfileState.Loading) }
    var attempt by remember { mutableIntStateOf(0) }
    var confirmSignOut by remember { mutableStateOf(false) }
    // The upgrade flow (choose, pay, promo code, receipt, status), over whichever page opened it.
    var flow by remember { mutableStateOf<com.echoledger.mobile.ui.FlowStart?>(null) }
    LaunchedEffect(attempt) {
        profile = ProfileState.Loading
        val account = vm.accountQuietly()
        val storage = vm.storage()
        profile =
            if (account == null && storage == null) ProfileState.Error else ProfileState.Ready(profileOf(account, storage, settings.plan))
    }
    // Back from a page goes to its group's page, from a group's page to Settings.
    val up: () -> Unit = {
        route = when (val r = route) {
            is SettingsRoute.Page -> SettingsTree.goalOf(r.id)?.let { SettingsRoute.Group(it, target = r.id) } ?: SettingsRoute.Root
            else -> SettingsRoute.Root
        }
    }
    androidx.activity.compose.BackHandler(enabled = route != SettingsRoute.Root) { up() }
    // The upgrade flow in the new design (plans, payment details, promo code, receipt, status) over the page that opened it.
    flow?.let { start ->
        com.echoledger.mobile.ui.v2.plan.V2UpgradeFlow(vm, start.planKey, start.feature, start.step, given = settings.plan) { flow = null }
        return
    }
    val open: (String, String?) -> Unit = { page, highlight -> route = routeFor(page, highlight) }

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
                onAccountLanguage = { vm.setAccountLanguage(it) }
            )

            "notifications" -> NotificationsPage(settings, vm::updateSettings, highlight, back)

            "captions" -> CaptionsPage(settings, vm::updateSettings, highlight, back)

            "plan" -> PlanPage(
                settings.plan,
                highlight,
                back,
                onOpenKey = { open("key", null) },
                onFlow = { flow = it },
                cancelRequest = { id -> vm.cancelUpgradeRequest(id).error },
                loadRequest = { vm.loadUpgradeRequest() }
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
                    onSetup = { open(SettingsTree.SETUP, null) }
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

            "calls" -> CallsPage(settings, vm::updateSettings, highlight, back, onSetup = { open(SettingsTree.SETUP, null) })

            "language" -> LanguagePage(vm, settings, highlight, back)

            "words" -> WordsPage(vm, settings, highlight, back)

            "key" -> KeyPage(vm, settings.plan, highlight, back)

            "devices" -> DevicesPage(highlight, back)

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
                    onSetup = { open(SettingsTree.SETUP, null) },
                    onBack = back
                )
            }

            "lock" -> AppLockPage(settings, vm::updateSettings, { vm.setWidgetHideTitles(it) }, highlight, back)

            // Export or delete my data opens Your data in Account & plan, lit.
            "privacy" -> PrivacyPage(settings, vm::updateSettings, highlight, { p ->
                open(p, if (p == "account") "account.export" else null)
            }, back)

            "storage" -> StoragePage(
                load = { vm.storage() },
                planStorage = settings.plan.limits["storage_bytes"],
                keepHours = settings.trashKeepHours,
                highlight = highlight,
                onBack = back
            )

            // Help v2 (guides, what's new, contact support) and its phone check; without Help's source, the phone check.
            // In About & help it is one row that opens it.
            "help" -> if (LocalSettingsSection.current.inGroup) {
                HelpSection { route = SettingsRoute.Page("help") }
            } else {
                val toSetup = { open(SettingsTree.SETUP, null) }
                if (help != null) HelpPage(vm, help, toSetup, back) else PhoneCheck(vm, toSetup, back)
            }

            else -> openClassicPage(id, back)
        }
    }

    when (val r = route) {
        is SettingsRoute.Page -> page(r.id, r.highlight, up)

        is SettingsRoute.Group -> when (r.goal) {
            // Setup & health is one page with its own frame (its checks and the capture helper).
            SettingsGoal.Setup -> setupPage(r.highlight, up)

            SettingsGoal.Account -> {
                val accountCalls = com.echoledger.mobile.ui.v2.account.accountActions()
                val data = DataActions(
                    account = { vm.account() },
                    startExport = { vm.startExport() },
                    exportStatus = { vm.exportStatus(it) },
                    signOutEverywhere = { vm.signOutEverywhere() },
                    deleteAccount = { password, code -> accountCalls.deleteAccount(password, code) }
                )
                com.echoledger.mobile.ui.v2.account.AccountAndPlanPage(
                    title = stringResource(r.goal.title),
                    serverUrl = settings.serverUrl,
                    signedIn = settings.serverUrl != null,
                    highlight = r.highlight,
                    target = r.target,
                    onBack = up,
                    modifier = modifier,
                    onSignedOut = { vm.unpair() },
                    language = {
                        AppLanguageChoice(settings, vm::updateSettings, { vm.setAccountLanguage(it) })
                    },
                    plan = {
                        AccountPlanSection(settings, r.target, onUsage = { open("plan", "plan.usage") }) { page("plan", r.highlight, up) }
                    },
                    yourData = { YourDataPage(data, settings.serverUrl, r.highlight, onBack = up) },
                    devices = { page("devices", r.highlight, up) }
                )
            }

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
 * Account & plan's Plan & usage section: this month's minutes first, as a bar that opens them (Home's usage meter,
 * docs/PLAN_V2_PARITY.md section 2), then [planPage], the plan's own page drawn in the section.
 */
@Composable
fun AccountPlanSection(settings: AppSettings, target: String?, onUsage: () -> Unit, planPage: @Composable () -> Unit) {
    val used = settings.plan.usedMinutes
    if (used != null) {
        SettingsSectionTitle(stringResource(R.string.v2_set_page_plan), Modifier.broughtIntoViewIf(target == "plan"))
        EchoGroupCard { UsageMeter(used, settings.plan.monthlyMinutes, onUsage) }
    }
    // With the minutes above it, the plan's page goes on under the same title.
    androidx.compose.runtime.CompositionLocalProvider(
        LocalSettingsSection provides LocalSettingsSection.current.copy(titles = used == null && LocalSettingsSection.current.titles)
    ) { planPage() }
}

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
    /** The line under the card opens the upgrade flow at a request's step (add the receipt, pay, its status). */
    onRequest: (com.echoledger.mobile.ui.FlowStep) -> Unit = {},
    /** A goal's row opens its page (UX-11, two levels); by default its first page's. */
    onOpenGroup: (SettingsGoal) -> Unit = { goal ->
        SettingsTree.goals.first { it.first == goal }.second.firstOrNull()?.let { onOpen(it, null) }
    }
) {
    val c = EchoV2.colors
    val res = LocalContext.current.resources
    var query by rememberSaveable { mutableStateOf(initialQuery) }
    val hits = remember(query, res) { SettingsSearch.search(res, query) }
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
                if (hits.isEmpty()) {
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
                return@LazyColumn
            }
            // This month's minutes show once: as the bar in Account & plan when the plan has them, else on the card.
            item {
                ProfileCardSlot(
                    profile,
                    onUpgrade,
                    onRetryProfile,
                    // This month's minutes show once: as the bar in Account & plan when the plan has them, else here.
                    showMinutes = settings.plan.usedMinutes == null,
                    upgrade = com.echoledger.mobile.ui.v2.shell.upgradeLook(settings.plan, signedIn),
                    // The card opens Profile (UX-11), the first section of Account & plan.
                    onOpenProfile = { onOpen("profile", null) }.takeIf { signedIn }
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
                        EchoSettingRow(
                            stringResource(goal.title),
                            subtitle = stringResource(goal.description),
                            icon = goal.icon,
                            onClick = { onOpenGroup(goal) }
                        )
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

/** This month's minutes as a bar ("120 of 300 minutes used"); it opens Plan & usage. */
@Composable
fun UsageMeter(used: Long, monthly: Long?, onClick: () -> Unit) {
    val c = EchoV2.colors
    val words = monthly?.let { stringResource(R.string.v2_set_usage_of, used.toInt(), it.toInt()) }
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
private fun HelpPage(vm: MainViewModel, help: HelpSource, onSetup: () -> Unit, onBack: () -> Unit) {
    var phoneCheck by remember { mutableStateOf(false) }
    if (phoneCheck) {
        androidx.activity.compose.BackHandler { phoneCheck = false }
        PhoneCheck(vm, onSetup) { phoneCheck = false }
    } else {
        V2HelpScreen(help, onPhoneCheck = { phoneCheck = true }, onBack = onBack)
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
