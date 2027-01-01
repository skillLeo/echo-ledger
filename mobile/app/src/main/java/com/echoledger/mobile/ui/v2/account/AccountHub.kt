package com.echoledger.mobile.ui.v2.account

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.rememberScrollState
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextOverflow
import com.echoledger.mobile.R
import com.echoledger.mobile.account.AccountFormat
import com.echoledger.mobile.account.AccountProblem
import com.echoledger.mobile.account.AccountResult
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.AccountDto
import com.echoledger.mobile.data.AccountSecurityDto
import com.echoledger.mobile.data.PasswordRulesDto
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.settings.broughtIntoViewIf
import com.echoledger.mobile.ui.v2.settings.focusedIf
import com.echoledger.mobile.ui.v2.settings.highlightedIf
import com.echoledger.mobile.ui.v2.shell.v2Text
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** The account pages, one level under Sign-in & security. */
enum class AccountRoute { Hub, Profile, Email, Password, TwoStep, Methods, Sessions }

/**
 * Sign-in & security (contract 2.0.0-l): who is signed in with their picture, then Profile, Email, Password, Two-step
 * sign-in, Google and passkeys, and Browsers and devices; [onYourData] (export, sign out everywhere, delete) where the
 * page that has them is elsewhere. A 401 calls the [onSignedOut] that was given as the page asked (an effect keeps what it
 * started with): it goes back to sign-in, for the sign-in the question went out with.
 */
@Composable
fun AccountSecurityPage(
    serverUrl: String?,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    onYourData: (() -> Unit)? = null,
    onSignedOut: () -> Unit = {},
    lit: Boolean = false,
    start: AccountRoute = AccountRoute.Hub
) {
    val actions = accountActions()
    var route by rememberSaveable { mutableStateOf(start) }
    var account by remember { mutableStateOf<AccountDto?>(null) }
    var security by remember { mutableStateOf<AccountSecurityDto?>(null) }
    var rules by remember { mutableStateOf<PasswordRulesDto?>(null) }
    var problem by remember { mutableStateOf<AccountProblem?>(null) }
    var loading by remember { mutableStateOf(true) }
    var reload by remember { mutableIntStateOf(0) }
    LaunchedEffect(reload) {
        when (val a = actions.account()) {
            is AccountResult.Done -> {
                account = a.value
                problem = null
            }

            is AccountResult.Failed -> {
                problem = a.problem
                if (a.problem == AccountProblem.SignedOut) onSignedOut()
            }
        }
        security = actions.security().valueOrNull ?: security
        if (rules == null) rules = actions.passwordRules()
        loading = false
    }
    // Back from a page goes to the page this started on; from that page (Profile, opened from the account sheet) it leaves.
    val back: () -> Unit = {
        if (route == start) {
            onBack()
        } else {
            route = start
            reload++
        }
    }
    // Registered before the pages, so a page's own Back (the recovery codes that can't be left unsaved) comes first.
    BackHandler(enabled = route != AccountRoute.Hub) { back() }
    val a = account
    val s = security
    if (route != AccountRoute.Hub && a != null) {
        val proof = ProofAccount(a.hasPassword, a.twoFactor, a.email)
        when (route) {
            AccountRoute.Profile -> ProfilePage(a, {
                account = it
            }, onEmail = { route = AccountRoute.Email }, onBack = back, modifier = modifier)

            AccountRoute.Email -> EmailPage(a, proof, { account = it }, onBack = back, modifier = modifier)

            AccountRoute.Password -> PasswordPage(a, rules, onDone = back, onBack = back, modifier = modifier)

            AccountRoute.TwoStep -> TwoStepPage(a, s?.twoFactor?.recoveryCodesLeft, onChanged = {
                reload++
            }, onBack = back, modifier = modifier)

            AccountRoute.Methods -> s?.let {
                SignInMethodsPage(a, it, serverUrl, onChanged = { reload++ }, onBack = back, modifier = modifier)
            }

            AccountRoute.Sessions -> s?.let { SessionsPage(it, onChanged = { reload++ }, onBack = back, modifier = modifier) }

            AccountRoute.Hub -> Unit
        }
        return
    }
    // While the account loads, the page it opens on has its own title (Profile from the account sheet).
    val title = if (start == AccountRoute.Profile) R.string.v2_acct_profile else R.string.v2_set_page_account
    AccountPage(stringResource(title), onBack, modifier) {
        when {
            a == null && loading -> EchoSkeletonList(rows = 4)

            a == null -> FormColumn {
                EchoBanner(
                    stringResource(R.string.v2_acct_load_failed),
                    EchoBannerKind.Error,
                    actionLabel = v2Text.tryAgain,
                    onAction = {
                        loading = true
                        reload++
                    }
                )
                ProblemBanner(problem?.takeIf { it == AccountProblem.SignedOut })
            }

            else -> AccountHubRows(a, s, lit, onOpen = { route = it }, onYourData = onYourData)
        }
    }
}

/** The hub's rows without the calls (tests). */
@Composable
fun AccountHubRows(
    account: AccountDto,
    security: AccountSecurityDto?,
    lit: Boolean,
    onOpen: (AccountRoute) -> Unit,
    onYourData: (() -> Unit)?
) {
    val c = EchoV2.colors
    FormColumn {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
            AccountAvatar(account.name ?: account.email, account.avatarUrl, account.avatarVersion, ownAvatarKey(account))
            Column(Modifier.weight(1f)) {
                Text(
                    account.name ?: account.email.orEmpty(),
                    style = EchoV2.type.content(account.name.orEmpty(), EchoV2.type.bodyStrong),
                    color = c.textPrimary,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis
                )
                account.email?.takeIf { account.name != null }?.let {
                    Text(
                        AccountFormat.ltr(it),
                        style = EchoV2.type.metaLatin,
                        color = c.textSecondary,
                        maxLines = 1,
                        overflow = TextOverflow.Ellipsis
                    )
                }
            }
        }
    }
    EchoSectionHeader(stringResource(R.string.v2_acct_section_signin), Modifier.highlightedIf(lit))
    EchoGroupCard {
        EchoSettingRow(
            stringResource(R.string.v2_acct_profile),
            subtitle = stringResource(R.string.v2_acct_profile_sub),
            icon = EchoIcons.Person,
            onClick = { onOpen(AccountRoute.Profile) }
        )
        EchoSettingRow(
            stringResource(R.string.v2_acct_email),
            value = if (account.pendingEmail != null) {
                stringResource(R.string.v2_acct_email_waiting_value)
            } else {
                account.email?.let(AccountFormat::ltr)
            },
            icon = EchoIcons.SignInEmail,
            onClick = { onOpen(AccountRoute.Email) }
        )
        SignInRows(account, security, onOpen)
        if (security != null) {
            EchoSettingRow(
                stringResource(R.string.v2_acct_sessions),
                subtitle = stringResource(R.string.v2_acct_sessions_sub),
                icon = EchoIcons.SignInSessions,
                onClick = { onOpen(AccountRoute.Sessions) }
            )
        }
    }
    onYourData?.let { open ->
        EchoSectionHeader(stringResource(R.string.v2_acct_section_data))
        EchoGroupCard { EchoSettingRow(stringResource(R.string.v2_acct_open_classic), icon = EchoIcons.Export, onClick = open) }
    }
}

/**
 * Password, Two-step sign-in, and Google and passkeys (the computer's Sign-in & security): each opens its page, each
 * with its own icon (UX-16: no row of Account & plan shares one). [back] is the row a page was opened from, focused
 * again when Back returns here.
 */
@Composable
fun SignInRows(account: AccountDto, security: AccountSecurityDto?, onOpen: (AccountRoute) -> Unit, back: AccountRoute? = null) {
    EchoSettingRow(
        stringResource(R.string.v2_acct_password),
        Modifier.focusedIf(back == AccountRoute.Password),
        value = stringResource(if (account.hasPassword) R.string.v2_acct_password_value_set else R.string.v2_acct_password_value_none),
        icon = EchoIcons.SignInPassword,
        onClick = { onOpen(AccountRoute.Password) }
    )
    EchoSettingRow(
        stringResource(R.string.v2_acct_two_step),
        Modifier.focusedIf(back == AccountRoute.TwoStep),
        value = stringResource(if (account.twoFactor) R.string.v2_set_value_on else R.string.v2_set_value_off),
        icon = EchoIcons.SignInTwoStep,
        onClick = { onOpen(AccountRoute.TwoStep) }
    )
    if (security != null) {
        EchoSettingRow(
            stringResource(R.string.v2_acct_methods),
            Modifier.focusedIf(back == AccountRoute.Methods),
            icon = EchoIcons.SignInMethods,
            onClick = { onOpen(AccountRoute.Methods) }
        )
    }
}

/**
 * Settings' Account & plan (UX-11, two levels): one page with Profile, then [plan] (Plan & usage), Sign-in & security
 * (with [everywhere], Sign out everywhere) and [devices] as titled sections, as on the computer; Email, Password,
 * Two-step sign-in, and Google and passkeys open as pages under it, Back returning to the row that opened them with the
 * page as it was (nothing read again unless the page changed something). Signed out, only [plan] shows. [highlight] is
 * a setting a search opened (lit and kept in view), [target] a section ("profile", "plan", "account", "devices").
 * [onSignedOut] as in [AccountSecurityPage].
 */
@Composable
fun AccountAndPlanPage(
    title: String,
    serverUrl: String?,
    signedIn: Boolean,
    highlight: String?,
    target: String?,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    onSignedOut: () -> Unit = {},
    plan: @Composable () -> Unit = {},
    everywhere: @Composable () -> Unit = {},
    /** A search for Sign-in & security lights its title. */
    signInLit: Boolean = false,
    devices: @Composable () -> Unit = {},
    /** The plan, for Profile's team workspace line. */
    planState: PlanState? = null,
    /** Profile asks whether the person is a man or a woman: only the call window's lines need it. */
    forms: Boolean = false
) {
    val actions = accountActions()
    var route by rememberSaveable { mutableStateOf(AccountRoute.Hub) }
    // The row the page under this one was opened from, and where this page was scrolled: kept while that page is open.
    var opener by rememberSaveable { mutableStateOf<AccountRoute?>(null) }
    val scroll = rememberScrollState()
    var account by remember { mutableStateOf<AccountDto?>(null) }
    var security by remember { mutableStateOf<AccountSecurityDto?>(null) }
    var rules by remember { mutableStateOf<PasswordRulesDto?>(null) }
    var problem by remember { mutableStateOf<AccountProblem?>(null) }
    var loading by remember { mutableStateOf(signedIn) }
    var reload by remember { mutableIntStateOf(0) }
    if (signedIn) {
        LaunchedEffect(reload) {
            when (val a = actions.account()) {
                is AccountResult.Done -> {
                    account = a.value
                    problem = null
                }

                is AccountResult.Failed -> {
                    problem = a.problem
                    if (a.problem == AccountProblem.SignedOut) onSignedOut()
                }
            }
            security = actions.security().valueOrNull ?: security
            if (rules == null) rules = actions.passwordRules()
            loading = false
        }
    }
    val open: (AccountRoute) -> Unit = {
        opener = it
        route = it
    }
    val back: () -> Unit = { route = AccountRoute.Hub }
    BackHandler(enabled = route != AccountRoute.Hub) { back() }
    val a = account
    val s = security
    if (route != AccountRoute.Hub && a != null) {
        val proof = ProofAccount(a.hasPassword, a.twoFactor, a.email)
        when (route) {
            AccountRoute.Email -> EmailPage(a, proof, { account = it }, onBack = back, modifier = modifier)

            // A password set or changed: the account is read again (its row says Set).
            AccountRoute.Password -> PasswordPage(a, rules, onDone = {
                reload++
                back()
            }, onBack = back, modifier = modifier)

            AccountRoute.TwoStep -> TwoStepPage(a, s?.twoFactor?.recoveryCodesLeft, onChanged = {
                reload++
            }, onBack = back, modifier = modifier)

            AccountRoute.Methods -> s?.let {
                SignInMethodsPage(a, it, serverUrl, onChanged = { reload++ }, onBack = back, modifier = modifier)
            }

            AccountRoute.Sessions -> s?.let { SessionsPage(it, onChanged = { reload++ }, onBack = back, modifier = modifier) }

            // Profile is a section of this page, not a page under it.
            AccountRoute.Profile, AccountRoute.Hub -> Unit
        }
        return
    }
    com.echoledger.mobile.ui.v2.settings.SettingsGroupColumn(title, target, onBack, modifier, scroll = scroll) {
        if (signedIn) {
            when {
                a == null && loading -> {
                    com.echoledger.mobile.ui.v2.settings.SettingsSectionTitle(stringResource(R.string.v2_acct_profile))
                    EchoSkeletonList(rows = 3)
                }

                a == null -> FormColumn {
                    EchoBanner(
                        stringResource(R.string.v2_acct_load_failed),
                        EchoBannerKind.Error,
                        actionLabel = v2Text.tryAgain,
                        onAction = {
                            loading = true
                            reload++
                        }
                    )
                    ProblemBanner(problem?.takeIf { it == AccountProblem.SignedOut })
                }

                else -> ProfilePage(
                    a,
                    { account = it },
                    onEmail = { open(AccountRoute.Email) },
                    onBack = onBack,
                    highlight = highlight,
                    emailFocused = opener == AccountRoute.Email,
                    plan = planState,
                    forms = forms
                )
            }
        }
        plan()
        if (signedIn && a != null) {
            // Sign-in & security, as on the computer: the password, two-step sign-in, Google and passkeys, Sign out everywhere.
            com.echoledger.mobile.ui.v2.settings.SettingsSectionTitle(
                stringResource(R.string.v2_set_page_account),
                Modifier.broughtIntoViewIf(target == "account").highlightedIf(signInLit)
            )
            EchoGroupCard { SignInRows(a, s, onOpen = open, back = opener) }
            everywhere()
        }
        if (signedIn) devices()
    }
}
