package com.echoledger.mobile.ui.v2

import android.app.Application
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performSemanticsAction
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.data.UpgradeRequestDto
import com.echoledger.mobile.ui.v2.shell.Profile
import com.echoledger.mobile.ui.v2.shell.ProfileCardSlot
import com.echoledger.mobile.ui.v2.shell.ProfileState
import com.echoledger.mobile.ui.v2.shell.UpgradeLook
import com.echoledger.mobile.ui.v2.shell.upgradeLook
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * Settings v2's profile card against classic's (docs/v2/audit/parity.csv PH-SET-001, 002): name, email, plan and
 * minutes, a tap opens Plan & usage; Upgrade filled on Free, outlined on a paid plan, none on the top plan, while a
 * request is open or for a team member.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], qualifiers = "w411dp-h2400dp-mdpi", application = Application::class)
class V2ProfileCardParityTest {
    @get:Rule
    val compose = createComposeRule()

    private val offers = listOf(
        PlanOfferDto("free", "Free", pricePkr = 0),
        PlanOfferDto("pro", "Pro", pricePkr = 2_500),
        PlanOfferDto("business", "Business", pricePkr = 12_499)
    )

    private fun plan(key: String, role: String? = "owner", request: UpgradeRequestDto? = null) =
        PlanState(name = key.replaceFirstChar { it.uppercase() }, key = key, role = role, offers = offers, upgrade = request)

    @Test
    fun upgradeIsFilledOnFreeOutlinedOnAPaidPlanAndAbsentOnTheTopOneOrWhileARequestIsOpen() {
        assertEquals(UpgradeLook.Filled, upgradeLook(plan("free"), signedIn = true, manual = true))
        assertEquals(UpgradeLook.Outlined, upgradeLook(plan("pro"), signedIn = true, manual = true))
        assertNull(upgradeLook(plan("business"), signedIn = true, manual = true))
        assertNull(
            upgradeLook(
                plan("free", request = UpgradeRequestDto(id = "r1", plan = "pro", status = "pending")),
                signedIn = true,
                manual = true
            )
        )
        // A decided request no longer holds it back.
        assertEquals(
            UpgradeLook.Filled,
            upgradeLook(
                plan("free", request = UpgradeRequestDto(id = "r1", plan = "pro", status = "declined")),
                signedIn = true,
                manual = true
            )
        )
        assertNull(upgradeLook(plan("free", role = "member"), signedIn = true, manual = true))
        assertNull(upgradeLook(plan("free"), signedIn = false, manual = true))
        // The Google Play build sells nothing here.
        assertNull(upgradeLook(plan("free"), signedIn = true, manual = false))
    }

    @Test
    fun theCardNamesThePlanAsTheServerNamesIt() {
        // The server's badge is in capitals ("BUSINESS"); the card says its name, as the desktop and the web do.
        val business = PlanState(name = "Business", key = "business", badge = "BUSINESS", offers = offers)
        assertEquals("Business", com.echoledger.mobile.ui.v2.shell.profileOf(null, null, business).plan)
        assertEquals("Pro", com.echoledger.mobile.ui.v2.shell.profileOf(null, null, PlanState(badge = "PRO")).plan)
        assertNull(com.echoledger.mobile.ui.v2.shell.profileOf(null, null, PlanState()).plan)
    }

    @Test
    fun freeWithoutThePlanOffersStillOffersUpgradeFilled() {
        // The server sent no offers (an older server, or entitlements not read yet): Free still has a plan above it.
        val free = PlanState(name = "Free", key = "free", role = "owner")
        assertEquals(UpgradeLook.Filled, upgradeLook(free, signedIn = true, manual = true))
        assertEquals(UpgradeLook.Filled, upgradeLook(PlanState(name = "Free", role = "owner"), signedIn = true, manual = true))
        // A paid plan without offers cannot tell whether one is above it: no Upgrade.
        assertNull(upgradeLook(PlanState(name = "Pro", key = "pro", role = "owner"), signedIn = true, manual = true))
        var upgraded = 0
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                ProfileCardSlot(ProfileState.Ready(profile), {
                    upgraded++
                }, {}, upgrade = upgradeLook(free, signedIn = true, manual = true))
            }
        }
        compose.onNode(hasText("Upgrade") and hasClickAction()).performClick()
        assertEquals(1, upgraded)
    }

    @Test
    fun aNewAccountFromTheAppStartsItsFreeTrialFirstWithUpgradeUnderIt() {
        var started = 0
        var upgraded = 0
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                ProfileCardSlot(
                    ProfileState.Ready(profile),
                    { upgraded++ },
                    {},
                    upgrade = UpgradeLook.Filled,
                    trial = PlanState.TrialOffer(7, "Pro") to { started++ }
                )
            }
        }
        compose.onNodeWithText("Everything in Pro for 7 days. No payment needed.").assertExists()
        val trial = compose.onNode(hasText("Start your free trial") and hasClickAction())
        val upgrade = compose.onNode(hasText("Upgrade") and hasClickAction())
        // The trial's button comes first, Upgrade under it.
        assertEquals(
            true,
            trial.fetchSemanticsNode().boundsInRoot.top < upgrade.fetchSemanticsNode().boundsInRoot.top
        )
        trial.performClick()
        upgrade.performClick()
        assertEquals(1, started)
        assertEquals(1, upgraded)
    }

    // 2.1 GB counted in 1024s, as the storage line counts.
    private val profile = Profile("Ayesha Siddiqui", "ayesha@bilaltraders.pk", "Free", 42, 120, 2_254_857_830, 31)

    private fun card(upgrade: UpgradeLook?, onOpenPlan: () -> Unit = {}) = compose.setContent {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            ProfileCardSlot(ProfileState.Ready(profile), {}, {}, upgrade = upgrade, onOpenPlan = onOpenPlan)
        }
    }

    @Test
    fun theCardSaysWhoThePlanAndTheMinutesAndATapOpensPlanAndUsage() {
        var opened = 0
        card(UpgradeLook.Filled) { opened++ }
        compose.onNodeWithText("Ayesha Siddiqui", substring = true).assertExists()
        compose.onNodeWithText("ayesha@bilaltraders.pk", substring = true).assertExists()
        compose.onAllNodesWithText("Free", substring = true).fetchSemanticsNodes().let { assertEquals(true, it.isNotEmpty()) }
        compose.onAllNodesWithText("42", substring = true).fetchSemanticsNodes().let { assertEquals(true, it.isNotEmpty()) }
        compose.onNodeWithText("Ayesha Siddiqui", substring = true).performSemanticsAction(SemanticsActions.OnClick)
        assertEquals(1, opened)
        compose.onAllNodes(hasText("Upgrade") and hasClickAction()).assertCountEquals(1)
    }

    @Test
    fun onTheTopPlanThereIsNoUpgrade() {
        card(upgrade = null)
        compose.onAllNodesWithText("Upgrade").assertCountEquals(0)
    }

    @Test
    fun onAPaidPlanUpgradeIsStillOffered() {
        var opened = 0
        card(UpgradeLook.Outlined) { opened++ }
        compose.onNodeWithText("Upgrade").performClick()
        // Upgrade is its own button: it does not open Plan & usage.
        assertEquals(0, opened)
    }

    @Test
    fun theCardLeavesStorageToTheStorageRow() {
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                ProfileCardSlot(ProfileState.Ready(profile.copy(retentionDays = 30)), {}, {})
            }
        }
        // Settings' Storage row says the space used and how long recordings are kept: the card doesn't say it twice.
        compose.onAllNodesWithText("GB", substring = true).assertCountEquals(0)
        compose.onAllNodesWithText("recordings", substring = true).assertCountEquals(0)
    }

    @Test
    fun inSettingsATapOnTheCardOpensProfileAndUpgradeStartsTheUpgrade() {
        // UX-11: the card opens Profile (Account & plan's first section); the plan has its own row there.
        val opened = mutableListOf<String>()
        var upgraded = 0
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                com.echoledger.mobile.ui.v2.settings.V2SettingsRoot(
                    settings = com.echoledger.mobile.data.AppSettings(plan = plan("free")),
                    profile = ProfileState.Ready(profile),
                    signedIn = true,
                    onUpgrade = { upgraded++ },
                    onRetryProfile = {},
                    onOpen = { page, _ -> opened += page },
                    onSignOut = {},
                    onBack = {}
                )
            }
        }
        compose.onNodeWithText("Ayesha Siddiqui", substring = true).performSemanticsAction(SemanticsActions.OnClick)
        assertEquals(listOf("profile"), opened)
        compose.onNode(hasText("Upgrade") and hasClickAction()).performClick()
        assertEquals(1, upgraded)
        assertEquals("Upgrade is its own button", listOf("profile"), opened)
    }
}
