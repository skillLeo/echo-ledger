package com.echoledger.mobile.testsupport

import android.app.Activity
import android.app.Service
import android.content.Intent
import android.os.Looper
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.test.core.app.ApplicationProvider
import androidx.work.testing.WorkManagerTestInitHelper
import com.echoledger.mobile.EchoLedgerApp
import java.time.Duration
import java.util.Locale
import java.util.TimeZone
import kotlinx.coroutines.cancel
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Before
import org.junit.Rule
import org.junit.rules.ExternalResource
import org.junit.rules.TestRule
import org.junit.runner.RunWith
import org.robolectric.Robolectric
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.android.controller.ActivityController
import org.robolectric.android.controller.ServiceController
import org.robolectric.annotation.Config

/**
 * Base class for tests that need the real application graph: Keystore-backed ciphers are swapped for in-memory ones,
 * persisted state is wiped, WorkManager runs in test mode (work is queued but never starts by itself) and a scripted
 * EchoLedger server is available on localhost.
 *
 * Everything a test starts (activities, services, view models, the graph's background scope) is stopped when it ends,
 * and the next test only begins once no app code is running any more, so tests cannot leak work into each other.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
abstract class AppTest {
    protected lateinit var app: EchoLedgerApp
    protected lateinit var server: FakeServer
    private lateinit var savedZone: TimeZone
    private lateinit var savedLocale: Locale
    private val activities = mutableListOf<ActivityController<*>>()
    private val services = mutableListOf<ServiceController<*>>()
    private val viewModels = mutableListOf<ViewModel>()

    /**
     * The very last of a test, after its own rules have closed their screens too: what the main thread was still given runs.
     * Compose draws the floating windows through one dispatcher for the whole process. A task or a frame it has ordered and that
     * goes away with a test is waited for from then on, and no window of a later test in that process is drawn any more.
     */
    @get:Rule(order = Int.MIN_VALUE)
    val lastFrame: TestRule = object : ExternalResource() {
        override fun after() {
            runCatching { shadowOf(Looper.getMainLooper()).idleFor(Duration.ofMillis(50)) }
        }
    }

    @Before
    fun prepareApp() {
        savedZone = TimeZone.getDefault()
        savedLocale = Locale.getDefault()
        TimeZone.setDefault(TimeZone.getTimeZone("UTC"))
        Locale.setDefault(Locale.US)
        forgetCachedViewModelFactory()
        app = ApplicationProvider.getApplicationContext()
        app.cancelStartCheck()
        bindSettingsDataStore(app)
        app.useTestCiphers()
        WorkManagerTestInitHelper.initializeTestWorkManager(app)
        com.echoledger.mobile.update.SelfUpdate.reset()
        // Each test is a new phone: no storage read, closed banner or shown sheet from an earlier one (STO-C).
        com.echoledger.mobile.net.StorageWatch.reset(app)
        // Each test is a new phone: no app icon read on an earlier one (an app installed there) may show on this one.
        com.echoledger.mobile.ui.design.AppIcons.forget()
        // Each test is a new process for screen-share privacy (CA-A4): every live-words window Private, nothing hidden by
        // the person, no screen share.
        com.echoledger.mobile.core.ShareGuard.resetForTest()
        // Robolectric's pipe is a file: its end is no helper that has gone. A test of that says so itself.
        com.echoledger.mobile.recording.RecordingService.pipeEndEndsRecording = { false }
        runBlocking { app.resetPersistedState() }
        server = FakeServer()
        // Since v1.6 the sign-in has a default server (production in builds on the owner's Mac): in tests it is the fake.
        com.echoledger.mobile.ui.MainViewModel.defaultServer = server.baseUrl
    }

    /**
     * AndroidViewModelFactory keeps the first Application it was given in a static field, which would hand every later
     * test's activity the previous test's application graph.
     */
    private fun forgetCachedViewModelFactory() {
        val factory = Class.forName("androidx.lifecycle.ViewModelProvider\$AndroidViewModelFactory")
        factory.getDeclaredField("_instance").apply { isAccessible = true }.set(null, null)
    }

    /** Builds an activity that is torn down after the test, so its Compose root cannot leak into the next one. */
    protected fun <T : Activity> buildActivity(type: Class<T>, intent: Intent? = null): ActivityController<T> {
        val controller = if (intent == null) Robolectric.buildActivity(type) else Robolectric.buildActivity(type, intent)
        activities += controller
        return controller
    }

    /** Builds a service that is destroyed after the test, so coroutines in its lifecycle scope stop with it. */
    protected fun <T : Service> buildService(type: Class<T>, intent: Intent): ServiceController<T> {
        val controller = Robolectric.buildService(type, intent)
        services += controller
        return controller
    }

    /** Closes a service in the middle of a test, as Android does when it ends the app: once, and not again after the test. */
    protected fun closeService(service: Service) {
        val controller = services.single { it.get() === service }
        services -= controller
        controller.destroy()
    }

    /** A view model the test created itself; its coroutines are cancelled when the test ends. */
    protected fun <T : ViewModel> T.clearedAfterTest(): T = also { viewModels += it }

    @After
    fun releaseApp() {
        // The call choice's windows live for the process: one a test left open never holds this test's app, and no card
        // step it asked for reaches the next test.
        runCatching { com.echoledger.mobile.overlay.DecisionPopup.resetForTest() }
        runCatching { com.echoledger.mobile.overlay.DecisionPopup.drainForTest() }
        runCatching { shadowOf(Looper.getMainLooper()).idle() }
        runCatching { com.echoledger.mobile.overlay.DecisionPopup.resetForTest() }
        runCatching { com.echoledger.mobile.overlay.StartBanner.hide() }
        activities.asReversed().forEach { runCatching { it.pause().stop().destroy() } }
        activities.clear()
        services.asReversed().forEach { runCatching { it.destroy() } }
        services.clear()
        viewModels.forEach { it.viewModelScope.cancel() }
        viewModels.clear()
        if (::app.isInitialized) {
            app.graph.scope.cancel()
            awaitAppIdle()
        }
        // Each test makes a new test WorkManager; the last one's database is closed, not left open for the process.
        runCatching { WorkManagerTestInitHelper.closeWorkDatabase() }
        closeSettingsDataStore()
        if (::server.isInitialized) server.close()
        TimeZone.setDefault(savedZone)
        Locale.setDefault(savedLocale)
    }
}
