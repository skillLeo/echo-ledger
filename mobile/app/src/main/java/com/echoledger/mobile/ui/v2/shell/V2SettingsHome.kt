package com.echoledger.mobile.ui.v2.shell

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.style.TextOverflow
import com.echoledger.mobile.data.AccountDto
import com.echoledger.mobile.data.StorageDto
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCard
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoSkeletonBlock
import com.echoledger.mobile.ui.v2.components.EchoSkeletonCircle
import com.echoledger.mobile.ui.v2.components.EchoStatus
import com.echoledger.mobile.ui.v2.components.EchoStatusKind
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** The profile card's content: who is signed in, the plan and the month's minutes (storage is Settings' Storage row's). */
data class Profile(
    val name: String?,
    val email: String?,
    val plan: String?,
    val usedMinutes: Long?,
    val monthlyMinutes: Long?,
    val storageBytes: Long?,
    val recordings: Int?,
    /** How long recordings are kept before the clean-up (the storage answer's `retention_days`). */
    val retentionDays: Int? = null,
    /** The person's picture (since 2.0.0-l); null shows the initials. */
    val avatarUrl: String? = null,
    val avatarVersion: Long? = null,
    /** While the account is to be deleted: when (the line under the card says so). */
    val deletesAt: String? = null,
    /** The storage answer says nothing is deleted (`retention_days` 0). */
    val retentionNever: Boolean = false,
    /** The month's minutes left (and Live Assist's), from the entitlements; null: the plain minutes line, or none. */
    val meter: ProfileMeter? = null
)

/** How the profile card offers Upgrade (classic's rule): filled on Free, outlined on a paid plan with one above it. */
enum class UpgradeLook { Filled, Outlined }

/**
 * Upgrade on the profile card, or null: none for a team member or viewer, on the top plan, while a request is open, on
 * a build without manual payments, or signed out.
 */
fun upgradeLook(
    plan: com.echoledger.mobile.core.PlanState,
    signedIn: Boolean,
    manual: Boolean = com.echoledger.mobile.ui.manualPayments
): UpgradeLook? {
    val member = plan.role == "member" || plan.role == "viewer"
    if (!manual || member || !signedIn || plan.upgrade?.open == true) return null
    // Free always has a plan above it, also before (or without) the server's offers.
    if (plan.isFree) return UpgradeLook.Filled
    return if (plan.higherPlans.isEmpty()) null else UpgradeLook.Outlined
}

/** What the profile card shows. */
sealed interface ProfileState {
    data object Loading : ProfileState
    data object Error : ProfileState
    data class Ready(val profile: Profile) : ProfileState
}

/**
 * A person's initials by the phone's one rule, the web's ([com.echoledger.mobile.core.PersonInitials], P-126): the first
 * and the last word's first letter, two Urdu or Arabic letters kept apart by a ZWNJ; empty when there is no name, and
 * [PersonAvatar] then shows the person icon.
 */
fun initialsOf(name: String?): String = com.echoledger.mobile.core.PersonInitials.of(name)

fun profileOf(account: AccountDto?, storage: StorageDto?, plan: com.echoledger.mobile.core.PlanState): Profile = Profile(
    name = account?.name,
    email = account?.email,
    // The server's name ("Business"), never its badge's capitals ("BUSINESS").
    plan = plan.name?.takeIf { it.isNotBlank() }
        ?: plan.badge?.takeIf { it.isNotBlank() }?.let(com.echoledger.mobile.core.PlanState::badgeText),
    usedMinutes = plan.usedMinutes,
    monthlyMinutes = plan.monthlyMinutes,
    storageBytes = storage?.recordingsBytes,
    recordings = storage?.recordingsCount,
    retentionDays = storage?.retentionDays?.takeIf { it > 0 },
    avatarUrl = account?.avatarUrl,
    avatarVersion = account?.avatarVersion,
    deletesAt = account?.deletesAt,
    retentionNever = storage?.retentionDays == 0,
    meter = ProfileMeters.of(plan)
)

/**
 * Settings from the avatar (behind `ui_v2.shell`): the profile card with the plan, the month's minutes, the storage and
 * Upgrade; "Classic look" while any v2 flag is on (`PUT /api/account/ui`); and every other setting in [onAllSettings].
 */
@Composable
fun V2SettingsHome(
    vm: MainViewModel,
    flags: UiFlags,
    onSwitchToClassic: (Boolean) -> Unit,
    onUpgrade: () -> Unit,
    onAllSettings: () -> Unit,
    onBack: () -> Unit,
    modifier: Modifier = Modifier
) {
    val settings by vm.settings.collectAsState()
    var state by remember { mutableStateOf<ProfileState>(ProfileState.Loading) }
    var attempt by remember { mutableIntStateOf(0) }
    LaunchedEffect(attempt) {
        state = ProfileState.Loading
        val account = vm.accountQuietly()
        val storage = vm.storage()
        state =
            if (account == null && storage == null) ProfileState.Error else ProfileState.Ready(profileOf(account, storage, settings.plan))
    }
    V2SettingsHomeContent(
        state = state,
        flags = flags,
        onSwitchToClassic = onSwitchToClassic,
        onUpgrade = onUpgrade,
        onAllSettings = onAllSettings,
        onRetry = { attempt++ },
        onBack = onBack,
        modifier = modifier,
        upgrade = upgradeLook(settings.plan, settings.serverUrl != null)
    )
}

/** Settings home without the view model (tests). */
@Composable
fun V2SettingsHomeContent(
    state: ProfileState,
    flags: UiFlags,
    onSwitchToClassic: (Boolean) -> Unit,
    onUpgrade: () -> Unit,
    onAllSettings: () -> Unit,
    onRetry: () -> Unit,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    upgrade: UpgradeLook? = UpgradeLook.Filled
) {
    val c = EchoV2.colors
    val text = v2Text
    Column(modifier.fillMaxSize().background(c.bgCanvas)) {
        EchoTopBar(text.settings, onBack = onBack)
        LazyColumn(Modifier.weight(1f)) {
            item { ProfileCardSlot(state, onUpgrade, onRetry, upgrade = upgrade) }
            if (flags.offersClassicSwitch) {
                item { SwitchBackToClassic { onSwitchToClassic(true) } }
            }
            item { EchoSettingRow(text.allSettings, icon = EchoIcons.Settings, onClick = onAllSettings) }
        }
    }
}

/** The profile card in its three states: loading (static skeleton), the account didn't load (banner), or ready. */
@Composable
fun ProfileCardSlot(
    state: ProfileState,
    onUpgrade: () -> Unit,
    onRetry: () -> Unit,
    /** False where this month's minutes have their own bar (Settings v2's Account & plan), so they show once. */
    showMinutes: Boolean = true,
    /** How Upgrade shows; null: not at all (the top plan, a request open, a team member). */
    upgrade: UpgradeLook? = UpgradeLook.Filled,
    /** A tap on the card opens Plan & usage; null: the card is not a button. */
    onOpenPlan: (() -> Unit)? = null,
    /** Settings in two levels (UX-11): a tap on the card opens Profile instead. */
    onOpenProfile: (() -> Unit)? = null,
    /** The free trial this account may still start (2.0.0-bt) and what opens its page; it comes before Upgrade. */
    trial: Pair<com.echoledger.mobile.core.PlanState.TrialOffer, () -> Unit>? = null
) {
    val text = v2Text
    val planWords = androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_set_page_plan)
    val profileWords = androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_acct_profile)
    val cardPadding = Modifier.padding(
        start = EchoTokens.Layout.pagePaddingMobile,
        end = EchoTokens.Layout.pagePaddingMobile,
        top = EchoTokens.Space.s8,
        bottom = EchoTokens.Space.s8
    )
    when (state) {
        ProfileState.Loading -> EchoCard(cardPadding, radius = EchoTokens.Radius.group) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
                EchoSkeletonCircle()
                Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                    EchoSkeletonBlock(fraction = 0.5f, height = EchoTokens.Space.s16)
                    EchoSkeletonBlock(fraction = 0.7f)
                }
            }
            EchoSkeletonBlock(fraction = 0.8f)
        }

        ProfileState.Error -> EchoBanner(
            text.accountError,
            EchoBannerKind.Error,
            cardPadding,
            actionLabel = text.tryAgain,
            onAction = onRetry
        )

        is ProfileState.Ready -> ProfileCard(
            state.profile,
            onUpgrade,
            cardPadding.then(
                when {
                    onOpenProfile != null -> Modifier.clickable(onClickLabel = profileWords, role = Role.Button, onClick = onOpenProfile)
                    onOpenPlan != null -> Modifier.clickable(onClickLabel = planWords, role = Role.Button, onClick = onOpenPlan)
                    else -> Modifier
                }
            ),
            showMinutes,
            upgrade,
            trial
        )
    }
}

@Composable
private fun ProfileCard(
    profile: Profile,
    onUpgrade: () -> Unit,
    modifier: Modifier,
    showMinutes: Boolean,
    upgrade: UpgradeLook?,
    trial: Pair<com.echoledger.mobile.core.PlanState.TrialOffer, () -> Unit>? = null
) {
    // The free trial first (2.0.0-bt): Upgrade stays, outlined under it.
    val kind = if (upgrade == UpgradeLook.Outlined || trial != null) EchoButtonKind.Secondary else EchoButtonKind.Primary
    val c = EchoV2.colors
    val text = v2Text
    EchoCard(modifier, radius = EchoTokens.Radius.group) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
            if (profile.avatarVersion != null) {
                com.echoledger.mobile.ui.v2.account.AccountAvatar(
                    profile.name ?: profile.email,
                    profile.avatarUrl,
                    profile.avatarVersion,
                    com.echoledger.mobile.account.AvatarCache.personOf(profile.avatarUrl, "me")
                )
            } else {
                PersonAvatar(initialsOf(profile.name ?: profile.email))
            }
            Column(Modifier.weight(1f)) {
                // The person's name in its own face (a Latin name keeps the Latin letters on the Urdu screens).
                val name = profile.name ?: profile.email ?: text.notSignedIn
                Text(
                    name,
                    style = EchoV2.type.content(name, EchoV2.type.bodyStrong),
                    color = c.textPrimary,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis
                )
                profile.email?.takeIf { profile.name != null }?.let {
                    Text(it, style = EchoV2.type.metaLatin, color = c.textSecondary, maxLines = 1, overflow = TextOverflow.Ellipsis)
                }
            }
        }
        val usage: @Composable (Modifier) -> Unit = { m ->
            Column(m, verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                profile.plan?.let { EchoStatus(text.plan(it), EchoStatusKind.Accent) }
                // The meter says the minutes left wherever the card is (Account & plan's bar is a page away).
                if (profile.meter != null) {
                    ProfileMeterLines(profile.meter, Modifier.fillMaxWidth())
                } else if (showMinutes && profile.usedMinutes != null && profile.monthlyMinutes != null) {
                    Text(
                        EchoV2.type.latinRuns(text.minutesUsed(profile.usedMinutes, profile.monthlyMinutes)),
                        style = EchoV2.type.meta,
                        color = c.textSecondary
                    )
                }
            }
        }
        // Upgrade goes under the usage lines, full width, at every text size: the lines keep the card's width (Urdu's
        // longer words never squeeze into a narrow column beside it).
        usage(Modifier.fillMaxWidth())
        trial?.let { (offer, onStart) ->
            val res = androidx.compose.ui.platform.LocalContext.current.resources
            val words = res.getQuantityString(com.echoledger.mobile.R.plurals.v2_fd_trial_offer, offer.days, offer.plan, offer.days)
            Text(EchoV2.type.latinRuns(words), style = EchoV2.type.meta, color = c.textSecondary, modifier = Modifier.fillMaxWidth())
            EchoButton(
                androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_fd_trial_start),
                onClick = onStart,
                modifier = Modifier.fillMaxWidth(),
                kind = EchoButtonKind.Primary
            )
        }
        if (upgrade != null) EchoButton(text.upgrade, onClick = onUpgrade, modifier = Modifier.fillMaxWidth(), kind = kind)
    }
}

/**
 * "Switch back to classic" (Settings and Settings › Appearance): the classic screens again on this phone; classic's
 * Settings › Appearance offers "Try the new design" back.
 */
@Composable
fun SwitchBackToClassic(onClick: () -> Unit) {
    val text = v2Text
    Column(
        Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Text(text.classicLookHelp, style = EchoV2.type.meta, color = EchoV2.colors.textSecondary)
        EchoButton(text.classicLook, onClick, kind = EchoButtonKind.Secondary)
    }
}
