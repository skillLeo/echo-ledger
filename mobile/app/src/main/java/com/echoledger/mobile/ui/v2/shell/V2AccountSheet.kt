package com.echoledger.mobile.ui.v2.shell

import android.content.res.Resources
import android.view.View
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.paneTitle
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.LayoutDirection
import com.echoledger.mobile.R
import com.echoledger.mobile.account.AccountFormat
import com.echoledger.mobile.account.AvatarCache
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.AccountDto
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.v2.account.AccountAvatar
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSegmented
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.settings.SignOutDialog
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** Who the account sheet is about: what the account says, or what the phone knows before it has been read. */
data class AccountSheetPerson(
    val name: String?,
    val email: String?,
    val avatarUrl: String? = null,
    /** Set while the account has a picture (it may still fail to load: the initials show then). */
    val avatarVersion: Long? = null
) {
    val hasPhoto: Boolean get() = avatarVersion != null

    companion object {
        fun of(account: AccountDto?, email: String?): AccountSheetPerson = AccountSheetPerson(
            account?.name?.takeIf { it.isNotBlank() },
            account?.email ?: email,
            account?.avatarUrl,
            account?.avatarVersion
        )
    }
}

/** Where the account sheet's rows lead; the sheet closes first (Theme changes in place and keeps it open). */
class AccountSheetActions(
    val onProfile: () -> Unit,
    val onTheme: (String) -> Unit,
    val onPlan: () -> Unit,
    val onSettings: () -> Unit,
    val onHelp: () -> Unit,
    val onSignOut: () -> Unit
)

/** The pages the sheet's rows open: the shell's routes. */
class AccountSheetRoutes(val onProfile: () -> Unit, val onPlan: () -> Unit, val onSettings: () -> Unit, val onHelp: () -> Unit)

/** The theme choices in the sheet's order (DES-08: Light, Dark, System), as Settings keeps them. */
val AccountSheetThemes = listOf("light", "dark", "system")

/**
 * "Free · 12 of 30 min used this month": the plan, and this month's minutes when the plan counts them ("12 minutes used
 * this month" without a limit, as on the desktop). The plan's name is the server's ("Free"), kept whole left to right in
 * an Urdu line.
 */
fun accountPlanLine(res: Resources, plan: PlanState): String {
    val rtl = res.configuration.layoutDirection == View.LAYOUT_DIRECTION_RTL
    val name = if (rtl) AccountFormat.ltr(plan.displayName) else plan.displayName
    val used = plan.usedMinutes?.toInt() ?: return name
    val monthly = plan.monthlyMinutes
    return if (monthly != null) {
        res.getString(R.string.v2_acct_sheet_plan_minutes, name, used, monthly.toInt())
    } else {
        res.getQuantityString(R.plurals.v2_acct_sheet_plan_minutes_unlimited, used, name, used)
    }
}

/**
 * The account sheet's state (DES-08, UX-18): whether it is open, the account it shows (read when the shell starts and
 * each time the sheet opens, so a picture just added shows), and whether Sign out is being confirmed.
 */
@Stable
class AccountSheetState(open: Boolean = false, confirmSignOut: Boolean = false) {
    var open by mutableStateOf(open)
    var confirmSignOut by mutableStateOf(confirmSignOut)
    var account by mutableStateOf<AccountDto?>(null)

    /**
     * What every avatar inside the shell shows and opens: "Account, <name>", the account sheet; and its [tip] if one
     * shows. With no name the email stands in (its first letter is the initial), the account's or else the phone's
     * [fallbackEmail].
     */
    fun entry(fallbackEmail: String?, tip: AvatarTipUi? = null): AccountEntry {
        val who = account?.name?.takeIf { it.isNotBlank() } ?: account?.email ?: fallbackEmail
        return AccountEntry(initialsOf(who), who, account?.avatarUrl, account?.avatarVersion, tip) { open = true }
    }

    companion object {
        /** The sheet and its question stay open across a rotation; the account is read again. */
        val Saver: Saver<AccountSheetState, List<Boolean>> = Saver(
            save = { listOf(it.open, it.confirmSignOut) },
            restore = { AccountSheetState(it[0], it[1]) }
        )
    }
}

/** The shell's account sheet, with the account read now and each time the sheet opens or closes. */
@Composable
fun rememberAccountSheet(vm: MainViewModel): AccountSheetState {
    val state = rememberSaveable(saver = AccountSheetState.Saver) { AccountSheetState() }
    LaunchedEffect(state.open) { vm.accountQuietly()?.let { state.account = it } }
    return state
}

/** The account sheet while [state] is open, and "Sign out?" (as in Settings) before signing out; its rows open [routes]. */
@Composable
fun AccountSheetHost(state: AccountSheetState, vm: MainViewModel, routes: AccountSheetRoutes) {
    val settings by vm.settings.collectAsState()
    if (state.open) {
        V2AccountSheet(
            person = AccountSheetPerson.of(state.account, settings.account?.email),
            plan = settings.plan,
            signedIn = settings.paired,
            themeMode = settings.themeMode,
            actions = AccountSheetActions(
                onProfile = routes.onProfile,
                onTheme = { mode -> vm.updateSettings { it.copy(themeMode = mode) } },
                onPlan = routes.onPlan,
                onSettings = routes.onSettings,
                onHelp = routes.onHelp,
                onSignOut = { state.confirmSignOut = true }
            ),
            onDismiss = { state.open = false }
        )
    }
    if (state.confirmSignOut) {
        SignOutDialog(
            onConfirm = {
                state.confirmSignOut = false
                state.account = null
                vm.unpair()
            },
            onDismiss = { state.confirmSignOut = false }
        )
    }
}

/** The account sheet from the bottom: who is signed in and their plan, then the account's few actions. */
@Composable
fun V2AccountSheet(
    person: AccountSheetPerson,
    plan: PlanState,
    signedIn: Boolean,
    themeMode: String,
    actions: AccountSheetActions,
    onDismiss: () -> Unit
) {
    val title = accountLabel(person.name ?: person.email)
    EchoBottomSheet(onDismiss = onDismiss) {
        // The rows scroll: on a small phone with large text they are taller than the screen. TalkBack names the sheet
        // "Account, <name>", like the avatar that opened it.
        Column(Modifier.semantics { paneTitle = title }.verticalScroll(rememberScrollState())) {
            V2AccountSheetBody(person, plan, signedIn, themeMode, actions, onDismiss)
        }
    }
}

/**
 * The sheet's content (also drawn on its own in tests): a 40 dp avatar with the name, the email and the plan; then Add
 * photo (only while there is no picture) or Edit profile, Theme (Light, Dark, System, chosen in place), Plan & usage,
 * Settings, Help and Sign out. Each row is at least 48 dp high.
 */
@Composable
fun V2AccountSheetBody(
    person: AccountSheetPerson,
    plan: PlanState,
    signedIn: Boolean,
    themeMode: String,
    actions: AccountSheetActions,
    onDismiss: () -> Unit
) {
    val c = EchoV2.colors
    val text = v2Text
    val res = LocalContext.current.resources
    fun go(run: () -> Unit): () -> Unit = {
        onDismiss()
        run()
    }
    Row(
        Modifier
            .fillMaxWidth()
            .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
            .semantics(mergeDescendants = true) { heading() },
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
    ) {
        AccountAvatar(
            person.name ?: person.email,
            person.avatarUrl,
            person.avatarVersion,
            AvatarCache.personOf(person.avatarUrl, "me"),
            size = HEADER_AVATAR
        )
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
            Text(
                person.name ?: person.email ?: text.notSignedIn,
                style = EchoV2.type.content(person.name ?: "", EchoV2.type.bodyStrong),
                color = c.textPrimary,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis
            )
            person.email?.takeIf { person.name != null }?.let {
                // An address reads left to right, also in an Urdu line.
                val email = if (LocalLayoutDirection.current == LayoutDirection.Rtl) AccountFormat.ltr(it) else it
                Text(email, style = EchoV2.type.metaLatin, color = c.textSecondary, maxLines = 1, overflow = TextOverflow.Ellipsis)
            }
            if (signedIn) Text(accountPlanLine(res, plan), style = EchoV2.type.meta, color = c.textSecondary)
        }
    }
    if (signedIn) {
        EchoSettingRow(
            stringResource(if (person.hasPhoto) R.string.v2_acct_sheet_edit_profile else R.string.v2_acct_sheet_add_photo),
            icon = if (person.hasPhoto) EchoIcons.SettingsProfile else PendingIcons.AddPhoto,
            onClick = go(actions.onProfile)
        )
    }
    ThemeChoice(themeMode, actions.onTheme)
    if (signedIn) {
        // The page's own name, so the row and the page it opens say the same.
        EchoSettingRow(stringResource(R.string.v2_set_page_plan), icon = EchoIcons.SettingsPlan, onClick = go(actions.onPlan))
    }
    EchoSettingRow(text.settings, icon = EchoIcons.Settings, onClick = go(actions.onSettings))
    EchoSettingRow(stringResource(R.string.v2_set_page_help), icon = EchoIcons.Help, onClick = go(actions.onHelp))
    if (signedIn) {
        EchoSettingRow(stringResource(R.string.v2_set_sign_out), icon = EchoIcons.SignOut, onClick = go(actions.onSignOut))
    }
}

/** Theme in the sheet: its name, then Light, Dark and System (48 dp each); a choice applies at once, the sheet stays. */
@Composable
private fun ThemeChoice(themeMode: String, onTheme: (String) -> Unit) {
    val c = EchoV2.colors
    Column(Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)) {
        Row(
            Modifier.padding(bottom = EchoTokens.Space.s8),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
        ) {
            Icon(EchoIcons.Palette, null, Modifier.size(EchoTokens.Icon.lg), tint = c.textSecondary)
            Text(stringResource(R.string.v2_set_theme), style = EchoV2.type.body, color = c.textPrimary)
        }
        EchoSegmented(
            options = listOf(
                stringResource(R.string.v2_set_value_light),
                stringResource(R.string.v2_set_value_dark),
                stringResource(R.string.v2_set_value_system)
            ),
            selectedIndex = AccountSheetThemes.indexOf(themeMode).takeIf { it >= 0 } ?: AccountSheetThemes.lastIndex,
            onSelect = { onTheme(AccountSheetThemes[it]) }
        )
    }
}

/** The avatar in the sheet's header (DES-08: 40 in the account menu). */
private val HEADER_AVATAR = EchoTokens.Component.avatarSize
