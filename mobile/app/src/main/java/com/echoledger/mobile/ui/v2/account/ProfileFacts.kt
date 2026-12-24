package com.echoledger.mobile.ui.v2.account

import android.content.res.Resources
import com.echoledger.mobile.R
import com.echoledger.mobile.core.PlanFormat
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.AccountDto
import com.echoledger.mobile.util.AppClock
import java.time.ZoneId
import java.util.Locale

/** What Profile shows besides the name and email, as on the computer: the team workspace and when the account began. */
object ProfileFacts {
    /** The roles the server sends, each with its words; any other role shows none. */
    private val roles = mapOf(
        "owner" to R.string.v2_acct_role_owner,
        "admin" to R.string.v2_acct_role_admin,
        "member" to R.string.v2_acct_role_member,
        "viewer" to R.string.v2_acct_role_viewer
    )

    /** The person's role, from the account or else the plan; null when it is not one of the four. */
    fun role(account: AccountDto, plan: PlanState?): String? = (account.workspace?.role ?: plan?.role)?.takeIf { it in roles }

    /** "Acme, Admin" for a team workspace (a role other than owner, or a plan with seats); null for one's own. */
    fun workspaceLine(res: Resources, account: AccountDto, plan: PlanState?): String? {
        val workspace = account.workspace?.name?.takeIf { it.isNotBlank() }
            ?: plan?.workspace?.takeIf { it.isNotBlank() }
            ?: return null
        val role = role(account, plan)
        val team = (role != null && role != "owner") || (plan?.limits?.get("seats")?.limit ?: 1L) > 1L
        if (!team) return null
        return role?.let { res.getString(R.string.v2_acct_workspace_role, workspace, res.getString(roles.getValue(it))) } ?: workspace
    }

    /** "9 Dec 2026": the day the account was made, in [locale]'s month names; null when the server didn't say. */
    fun since(account: AccountDto, locale: Locale, zone: ZoneId = AppClock.zone()): String? =
        PlanFormat.dateWithYear(account.createdAt, zone, locale)
}
