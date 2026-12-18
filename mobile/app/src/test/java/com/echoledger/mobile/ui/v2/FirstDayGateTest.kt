package com.echoledger.mobile.ui.v2

import android.app.Application
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.ui.v2.home.FirstDay
import com.echoledger.mobile.ui.v2.home.FirstDayState
import com.echoledger.mobile.ui.v2.home.FirstDayStore
import com.echoledger.mobile.ui.v2.home.FirstDaySync
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.UnconfinedTestDispatcher
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * When the first day is decided (only after this account's own list has come in a sync that worked) and when Live
 * Assist's step is done (only once a Live Assist session has really started, for the account signed in then).
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], application = Application::class)
class FirstDayGateTest {
    private val a = "https://ledger.example.com|ayesha@example.test"
    private val b = "https://ledger.example.com|bilal@example.test"

    /** One step of the shell: what the sync says now, then the decision for [account] with its list [fresh] or not. */
    private fun FirstDaySync.decide(
        state: FirstDayState,
        account: String?,
        syncing: Boolean,
        ok: Boolean,
        hasSynced: Boolean,
        fresh: Boolean
    ): FirstDayState {
        step(syncing, account, ok, hasSynced)
        return FirstDay.decide(state, account != null && syncedFor == account, fresh)
    }

    @Test fun `an empty list before any sync decides nothing`() {
        val sync = FirstDaySync()
        // The phone's own list is empty at first: not yet a first day, nor not one.
        assertNull(sync.decide(FirstDayState(), a, syncing = false, ok = true, hasSynced = false, fresh = true).eligible)
        // A sync under way: still nothing.
        assertNull(sync.decide(FirstDayState(), a, syncing = true, ok = true, hasSynced = false, fresh = true).eligible)
        // Even a list kept from an earlier run (hasSynced from the cache) waits for this run's own sync.
        assertNull(FirstDaySync().decide(FirstDayState(), a, syncing = false, ok = true, hasSynced = true, fresh = true).eligible)
    }

    @Test fun `a failed sync decides nothing, the next one that works does`() {
        val sync = FirstDaySync()
        var day = sync.decide(FirstDayState(), a, syncing = true, ok = true, hasSynced = false, fresh = true)
        day = sync.decide(day, a, syncing = false, ok = false, hasSynced = false, fresh = true)
        assertNull(day.eligible)
        // Offline with a cached sync point: still not decided.
        day = sync.decide(day, a, syncing = true, ok = false, hasSynced = true, fresh = true)
        day = sync.decide(day, a, syncing = false, ok = false, hasSynced = true, fresh = true)
        assertNull(day.eligible)
        day = sync.decide(day, a, syncing = true, ok = true, hasSynced = true, fresh = true)
        day = sync.decide(day, a, syncing = false, ok = true, hasSynced = true, fresh = true)
        assertEquals(true, day.eligible)
    }

    @Test fun `signing out and in as another account waits for that account's own sync`() {
        val sync = FirstDaySync()
        var dayA = sync.decide(FirstDayState(), a, syncing = true, ok = true, hasSynced = false, fresh = false)
        dayA = sync.decide(dayA, a, syncing = false, ok = true, hasSynced = true, fresh = false)
        assertEquals(false, dayA.eligible)
        // Signed out (no account), then in as Bilal: A's finished sync is not Bilal's.
        assertNull(sync.decide(FirstDayState(), null, syncing = false, ok = true, hasSynced = false, fresh = true).eligible)
        var dayB = sync.decide(FirstDayState(), b, syncing = false, ok = true, hasSynced = true, fresh = true)
        assertNull(dayB.eligible)
        // A sync that began for A and ends after the switch counts for nobody.
        val racing = FirstDaySync()
        racing.step(true, a, ok = true, hasSynced = false)
        dayB = racing.decide(FirstDayState(), b, syncing = false, ok = true, hasSynced = true, fresh = true)
        assertNull(dayB.eligible)
        // Bilal's own sync decides Bilal's day.
        dayB = sync.decide(dayB, b, syncing = true, ok = true, hasSynced = false, fresh = true)
        dayB = sync.decide(dayB, b, syncing = false, ok = true, hasSynced = true, fresh = true)
        assertEquals(true, dayB.eligible)
    }

    @OptIn(ExperimentalCoroutinesApi::class)
    @Test
    fun `Live Assist's step is done only when a session really starts, for the account signed in`() = runTest(UnconfinedTestDispatcher()) {
        val store = FirstDayStore(ApplicationProvider.getApplicationContext())
        store.save(a, FirstDayState(eligible = true))
        store.save(b, FirstDayState(eligible = true))
        val session = MutableStateFlow<Any?>(null)
        var account: String? = a
        val watching = launch { FirstDay.coachWhenStarted(session, { account }, store) }
        // Opening Live Assist (Start on the step) starts nothing: not done.
        assertFalse(store.get(a).coach)
        session.value = "s-1"
        assertTrue(store.get(a).coach)
        assertFalse(store.get(b).coach)
        // Bilal signs in; a session ending is not a start, and nothing is kept without an account.
        session.value = null
        account = null
        session.value = "s-2"
        assertFalse(store.get(b).coach)
        session.value = null
        account = b
        session.value = "s-3"
        assertTrue(store.get(b).coach)
        // What else was kept stays.
        assertEquals(true, store.get(b).eligible)
        watching.cancel()
    }

    @Test fun `the server's config keeps the trial's days the plan answer gave`() {
        val before = PlanState(trialDaysLeft = 4)
        assertEquals(4, PlanState.from(null, null, keep = before).trialDaysLeft)
        assertNull(PlanState.from(null, null).trialDaysLeft)
    }
}
