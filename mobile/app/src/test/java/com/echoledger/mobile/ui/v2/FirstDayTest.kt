package com.echoledger.mobile.ui.v2

import android.app.Application
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.EntitlementsDto
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.home.ChecklistItem
import com.echoledger.mobile.ui.v2.home.FirstDay
import com.echoledger.mobile.ui.v2.home.FirstDayInput
import com.echoledger.mobile.ui.v2.home.FirstDayState
import com.echoledger.mobile.ui.v2.home.FirstDayStore
import com.echoledger.mobile.ui.v2.home.FirstDayUi
import com.echoledger.mobile.ui.v2.home.HomeModel
import com.echoledger.mobile.ui.v2.home.LibraryTopActions
import com.echoledger.mobile.ui.v2.home.UseCase
import com.echoledger.mobile.ui.v2.home.V2LibraryTop
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * The first day on the phone (PR-H06), as on the desktop: once the server's list has come, an account with nothing set up
 * and nothing recorded is on its first day (decided once, kept per account). Then the top of Library asks what
 * EchoLedger is for (calls, meetings or interviews), interviews put Live Assist's coach first, a sample recording is
 * there to explore, and the free Pro trial's days left are said while there is a trial.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], application = Application::class, qualifiers = "w393dp-h852dp-xhdpi")
class FirstDayTest {
    @get:Rule val compose = createComposeRule()

    private val fresh = HomeFixtures.facts(captureReady = false, mic = false, notifications = false, library = false, language = null)
    private val using = HomeFixtures.facts()

    @Test fun `the account key is the server and the email, in one form`() {
        assertEquals(
            "https://ledger.example.com|ayesha@example.test",
            FirstDay.account("https://Ledger.example.com/", " Ayesha@Example.test ")
        )
        assertNull(FirstDay.account(null, "a@b.c"))
        assertNull(FirstDay.account("https://x", null))
    }

    @Test fun `a first day is nothing set up and nothing recorded, decided once and only after the server's list`() {
        assertTrue(FirstDay.fresh(fresh))
        assertFalse(FirstDay.fresh(using))
        assertFalse("a recording on the server", FirstDay.fresh(fresh.copy(library = using.library)))
        assertFalse("permissions given", FirstDay.fresh(fresh.copy(micAllowed = true, notificationsAllowed = true)))
        // Before the first sync nothing is decided (a new phone's own list is empty until then).
        assertNull(FirstDay.decide(FirstDayState(), synced = false, fresh = true).eligible)
        assertEquals(true, FirstDay.decide(FirstDayState(), synced = true, fresh = true).eligible)
        assertEquals(false, FirstDay.decide(FirstDayState(), synced = true, fresh = false).eligible)
        // Decided once: later facts don't change it.
        assertEquals(false, FirstDay.decide(FirstDayState(eligible = false), synced = true, fresh = true).eligible)
        assertEquals(true, FirstDay.decide(FirstDayState(eligible = true), synced = true, fresh = false).eligible)
    }

    @Test fun `the question only on an undecided-free first day, once`() {
        assertTrue(FirstDayState(eligible = true).asks)
        assertFalse(FirstDayState(eligible = null).asks)
        assertFalse(FirstDayState(eligible = false).asks)
        assertFalse(FirstDayState(eligible = true, useCase = UseCase.Calls).asks)
        assertFalse(FirstDayState(eligible = true, skipped = true).asks)
    }

    @Test fun `the checklist follows the answer only on a first day`() {
        val base = fresh
        fun items(day: FirstDayInput?) = HomeModel.checklist(base.copy(firstDay = day)).map { it.first }
        val asBefore = listOf(ChecklistItem.Capture, ChecklistItem.Permissions, ChecklistItem.FirstRecording, ChecklistItem.Language)
        assertEquals(asBefore, items(null))
        assertEquals(
            asBefore + ChecklistItem.Sample,
            items(FirstDayInput(UseCase.Calls, sample = false, coach = false, coachAvailable = true))
        )
        assertEquals(
            listOf(ChecklistItem.Coach) + asBefore + ChecklistItem.Sample,
            items(FirstDayInput(UseCase.Interviews, sample = false, coach = false, coachAvailable = true))
        )
        assertEquals(
            asBefore + ChecklistItem.Sample,
            items(FirstDayInput(UseCase.Interviews, sample = false, coach = false, coachAvailable = false))
        )
        // Everything done: no card.
        val done = using.copy(firstDay = FirstDayInput(UseCase.Interviews, sample = true, coach = true, coachAvailable = true))
        assertTrue(HomeModel.checklist(done).isEmpty())
        val sampleLeft = HomeModel.checklist(
            using.copy(firstDay = FirstDayInput(null, sample = false, coach = false, coachAvailable = true))
        )
        assertEquals(ChecklistItem.Sample to false, sampleLeft.last())
    }

    @Test fun `kept for each account on this phone`() {
        val store = FirstDayStore(ApplicationProvider.getApplicationContext())
        val ayesha = FirstDay.account("https://ledger.example.com", "ayesha@example.test")
        val bilal = FirstDay.account("https://ledger.example.com", "bilal@example.test")
        store.save(ayesha, FirstDayState(eligible = true, useCase = UseCase.Interviews, sample = true))
        assertEquals(FirstDayState(eligible = true, useCase = UseCase.Interviews, sample = true), store.get(ayesha))
        assertEquals(FirstDayState(), store.get(bilal))
        assertEquals(FirstDayState(), store.get(null))
    }

    @Test fun `the trial's days come from the plan, none without a trial`() {
        fun plan(json: String) = PlanState.withEntitlements(PlanState(), ApiJson.decodeFromString(EntitlementsDto.serializer(), json))
        assertEquals(5, plan("""{"plan":{"key":"pro","name":"Pro","trial":{"days_left":5,"after":"free"}}}""").trialDaysLeft)
        assertNull(plan("""{"plan":{"key":"pro","name":"Pro","trial":null}}""").trialDaysLeft)
        assertNull(plan("""{"plan":{"key":"free","name":"Free"}}""").trialDaysLeft)
    }

    @Test fun `the trial minutes come from the plan and stay until the entitlements come again`() {
        fun plan(json: String) = PlanState.withEntitlements(PlanState(), ApiJson.decodeFromString(EntitlementsDto.serializer(), json))
        val trying = plan("""{"plan":{"key":"free","name":"Free","trial_minutes_left":45}}""")
        assertEquals(45L, trying.trialMinutesLeft)
        assertEquals(0L, plan("""{"plan":{"key":"pro","name":"Pro"}}""").trialMinutesLeft)
        // The config's plan alone doesn't say them: what is known stays.
        assertEquals(45L, PlanState.from(null, null, keep = trying).trialMinutesLeft)
    }

    @Test fun `a new account from the app may start its free trial, never while one runs, after one or from an older server`() {
        fun plan(json: String) = PlanState.withEntitlements(PlanState(), ApiJson.decodeFromString(EntitlementsDto.serializer(), json))
        val offer = """"trial_offer":{"url":"https://ledger.example.com/app/trial","days":7,"plan":"pro"}"""
        val plans = """"plans":[{"key":"pro","name":"Pro","badge":"PRO"}]"""
        assertEquals(PlanState.TrialOffer(7, "Pro"), plan("""{"plan":{"key":"free","name":"Free",$offer},$plans}""").trialOffer)
        // Its name from the plans on offer, else its key in sentence case.
        assertEquals("Pro", plan("""{"plan":{"key":"free","name":"Free",$offer}}""").trialOffer?.plan)
        assertNull(plan("""{"plan":{"key":"pro","name":"Pro","trial":{"days_left":5,"after":"free"},$offer}}""").trialOffer)
        assertNull(plan("""{"plan":{"key":"free","name":"Free","trial_offer":null}}""").trialOffer)
        assertNull(plan("""{"plan":{"key":"free","name":"Free"}}""").trialOffer)
        // The page is this phone's own server's, never another address.
        assertEquals("https://ledger.example.com/app/trial", PlanState.trialPage("https://ledger.example.com/"))
        assertNull(PlanState.trialPage(null))
    }

    @Test fun `the top of Library offers the free trial while none runs, and its button opens the trial page`() {
        var started = 0
        var days by mutableStateOf<Int?>(null)
        compose.setContent {
            EchoV2Theme(language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2LibraryTop(
                        emptyList(),
                        false,
                        null,
                        actions,
                        trialDays = days,
                        trialOffer = PlanState.TrialOffer(7, "Pro"),
                        onStartTrial = { started++ }
                    )
                }
            }
        }
        compose.onNodeWithText("Everything in Pro for 7 days. No payment needed.").assertExists()
        compose.onNodeWithText("Start your free trial").performClick()
        assertEquals(1, started)
        days = 7
        compose.waitForIdle()
        compose.onNodeWithText("Start your free trial").assertDoesNotExist()
        compose.onNodeWithText("7 days left in your free Pro trial").assertExists()
    }

    @Test fun `the free trial's offer in Urdu`() {
        compose.setContent {
            EchoV2Theme(language = EchoLanguage.Urdu) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2LibraryTop(emptyList(), false, null, actions, trialOffer = PlanState.TrialOffer(7, "Pro"))
                }
            }
        }
        // The window's language follows the theme a moment later.
        compose.waitUntil(5_000) { compose.onAllNodesWithText("اپنی مفت آزمائش شروع کریں").fetchSemanticsNodes().isNotEmpty() }
        compose.onNodeWithText("Pro کی ہر سہولت 7 دن کے لیے۔ کوئی ادائیگی نہیں چاہیے۔").assertExists()
    }

    private val actions = LibraryTopActions({}, {}, {}, {}, {}, {}, {}, {})

    @Test fun `the top of Library asks, opens the sample, and says the trial's days`() {
        var answer: UseCase? = null
        var skipped = false
        var seen = 0
        var plans = 0
        var day by mutableStateOf(FirstDayState(eligible = true))
        compose.setContent {
            EchoV2Theme(language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2LibraryTop(
                        HomeModel.checklist(
                            fresh.copy(firstDay = FirstDayInput(day.useCase, day.sample, day.coach, coachAvailable = true))
                        ),
                        false,
                        null,
                        actions,
                        firstDay = FirstDayUi(
                            day,
                            onUseCase = {
                                answer = it
                                day = day.copy(useCase = it)
                            },
                            onSkip = { skipped = true },
                            onSampleSeen = {
                                seen++
                                day = day.copy(sample = true)
                            },
                            onCoach = {}
                        ),
                        trialDays = 5,
                        onPlans = { plans++ }
                    )
                }
            }
        }
        compose.onNodeWithText("What will you use EchoLedger for?").assertExists()
        compose.onNodeWithText("5 days left in your free Pro trial").assertExists()
        compose.onNodeWithText("See plans").performClick()
        assertEquals(1, plans)
        compose.onNodeWithText("Not now").performClick()
        assertTrue(skipped)
        compose.onNodeWithText("Interviews").performClick()
        assertEquals(UseCase.Interviews, answer)
        compose.onNodeWithText("What will you use EchoLedger for?").assertDoesNotExist()
        compose.onNodeWithText("Get ready with Call Assistant").assertExists()
        compose.onNodeWithText("Explore a sample recording").assertExists()
        compose.onNodeWithText("Open").performClick()
        compose.onNodeWithText("Sample recording").assertExists()
        compose.onNodeWithText("Summary").assertExists()
        compose.onNodeWithText("Transcript").assertExists()
        compose.onNodeWithContentDescription("Close").performClick()
        compose.waitForIdle()
        assertEquals(1, seen)
        compose.onAllNodesWithText("Sample recording").assertCountEqualsZero()
    }

    @Test fun `in Urdu`() {
        compose.setContent {
            EchoV2Theme(language = EchoLanguage.Urdu) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2LibraryTop(
                        HomeModel.checklist(fresh.copy(firstDay = FirstDayInput(null, false, false, true))),
                        false,
                        null,
                        actions,
                        firstDay = FirstDayUi(FirstDayState(eligible = true), {}, {}, {}, {}),
                        trialDays = 1
                    )
                }
            }
        }
        compose.onNodeWithText("آپ EchoLedger کس کام کے لیے استعمال کریں گے؟").assertExists()
        compose.onNodeWithText("انٹرویوز").assertExists()
        compose.onNodeWithText("نمونے کی ریکارڈنگ دیکھیں").assertExists()
        compose.onNodeWithText("آپ کی مفت پرو آزمائش کا 1 دن باقی ہے").assertExists()
    }

    @Test fun `not on a first day - no question, no sample, as before`() {
        compose.setContent {
            EchoV2Theme(language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2LibraryTop(
                        HomeModel.checklist(fresh),
                        false,
                        null,
                        actions,
                        firstDay = FirstDayUi(FirstDayState(eligible = false), {}, {}, {}, {})
                    )
                }
            }
        }
        compose.onNodeWithText("What will you use EchoLedger for?").assertDoesNotExist()
        compose.onNodeWithText("Explore a sample recording").assertDoesNotExist()
        compose.onNodeWithText("free Pro trial", substring = true).assertDoesNotExist()
    }
}

private fun androidx.compose.ui.test.SemanticsNodeInteractionCollection.assertCountEqualsZero() {
    assertEquals(0, fetchSemanticsNodes().size)
}
