package com.echoledger.mobile.ui.v2

import android.content.res.Configuration
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.AccountDto
import com.echoledger.mobile.data.AccountWorkspaceDto
import com.echoledger.mobile.data.LimitDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.account.ProfileFacts
import com.echoledger.mobile.ui.v2.account.ProfilePage
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.time.ZoneOffset
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Profile shows what the computer's does besides the name and email (bugs/PARITY.md section 3): "Not verified" on an
 * address not yet confirmed, a team workspace with the person's role, and the day the account began.
 */
class ProfileDetailsTest : ScreenTest() {
    private fun account(role: String? = "owner", verified: Boolean = true, workspace: String? = "Acme") = AccountDto(
        name = "Sana Malik",
        email = "sana@example.com",
        emailVerified = verified,
        createdAt = "2026-12-09T10:00:00Z",
        workspace = AccountWorkspaceDto(id = 7, name = workspace, role = role)
    )

    private fun seats(n: Long) = PlanState(limits = mapOf("seats" to LimitDto(limit = n)))

    @Test
    fun theWorkspaceLineIsForATeamOnly() {
        val res = app.resources
        assertNull("one's own workspace says nothing", ProfileFacts.workspaceLine(res, account(), null))
        assertNull("a one-seat plan is still one's own", ProfileFacts.workspaceLine(res, account(), seats(1)))
        assertEquals("Acme, Admin", ProfileFacts.workspaceLine(res, account(role = "admin"), null))
        assertEquals("Acme, Viewer", ProfileFacts.workspaceLine(res, account(role = "viewer"), null))
        assertEquals("the owner of a team plan", "Acme, Owner", ProfileFacts.workspaceLine(res, account(), seats(5)))
        assertEquals(
            "a role it doesn't know shows the name alone",
            "Acme",
            ProfileFacts.workspaceLine(res, account(role = "guest"), seats(3))
        )
        assertEquals(
            "the plan's name and role when the account has none",
            "Bilal Traders, Member",
            ProfileFacts.workspaceLine(res, AccountDto(email = "a@b.c"), PlanState(workspace = "Bilal Traders", role = "member"))
        )
        assertNull("no name, no line", ProfileFacts.workspaceLine(res, account(role = "admin", workspace = " "), null))
        val urdu = app.createConfigurationContext(Configuration(res.configuration).apply { setLocale(Locale("ur")) }).resources
        assertEquals("Acme، ایڈمن", ProfileFacts.workspaceLine(urdu, account(role = "admin"), null))
    }

    @Test
    fun memberSinceIsTheDayTheAccountBegan() {
        assertEquals("9 Dec 2026", ProfileFacts.since(account(), Locale.ENGLISH, ZoneOffset.UTC))
        assertNull(ProfileFacts.since(AccountDto(email = "a@b.c"), Locale.ENGLISH, ZoneOffset.UTC))
    }

    private fun show(a: AccountDto, plan: PlanState? = null, language: EchoLanguage = EchoLanguage.English, forms: Boolean = false) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                ProfilePage(a, onChanged = {}, onEmail = {}, onBack = {}, plan = plan, forms = forms)
            }
        }
    }

    @Test
    fun anUnconfirmedTeamAccountShowsNotVerifiedItsWorkspaceAndSince() {
        show(account(role = "admin", verified = false))
        pumpUntil("Member since") { compose.onAllNodesWithText("Member since").fetchSemanticsNodes().isNotEmpty() }
        compose.onNodeWithText("Not verified").assertExists()
        compose.onNodeWithText("Workspace").assertExists()
        compose.onNodeWithText("Acme, Admin").assertExists()
        compose.onNodeWithText("9 Dec 2026").assertExists()
    }

    @Test
    fun manOrWomanStartsWithNotSaidAndGivesThreeChoices() {
        show(account(), forms = true)
        compose.onNodeWithText("Man or woman").assertExists()
        compose.onNodeWithText("Not said").assertExists()
        compose.onNodeWithText("Man or woman").performClick()
        pumpUntil("the choices") { compose.onAllNodesWithText("Woman").fetchSemanticsNodes().isNotEmpty() }
        compose.onNodeWithText("Man").assertExists()
        assertTrue(compose.onAllNodesWithText("Not said").fetchSemanticsNodes().size == 2)
    }

    @Test
    fun aConfirmedOwnAccountShowsOnlySince() {
        show(account())
        assertTrue(compose.onAllNodesWithText("Man or woman").fetchSemanticsNodes().isEmpty())
        pumpUntil("Member since") { compose.onAllNodesWithText("Member since").fetchSemanticsNodes().isNotEmpty() }
        assertTrue(compose.onAllNodesWithText("Not verified").fetchSemanticsNodes().isEmpty())
        assertTrue(compose.onAllNodesWithText("Workspace").fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun profileDetailsInUrdu() {
        show(account(verified = false), plan = seats(5), language = EchoLanguage.Urdu)
        pumpUntil("کب سے ممبر ہیں") { compose.onAllNodesWithText("کب سے ممبر ہیں").fetchSemanticsNodes().isNotEmpty() }
        compose.onNodeWithText("تصدیق شدہ نہیں").assertExists()
        compose.onNodeWithText("ورک اسپیس").assertExists()
        compose.onNodeWithText("Acme، مالک").assertExists()
    }
}
