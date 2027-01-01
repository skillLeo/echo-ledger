package com.echoledger.mobile.ui

import android.app.Activity
import androidx.activity.compose.setContent
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.junit4.createEmptyComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.ViewModel
import androidx.lifecycle.ViewModelProvider
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.simulateBiometrics
import com.echoledger.mobile.testsupport.simulateScreenLock
import java.util.concurrent.atomic.AtomicInteger
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

/** The pure parts of the app lock: availability, the no-trap rule and the cover screen. */
@Config(sdk = [34], qualifiers = "w411dp-h2400dp-mdpi")
class BiometricLockTest : AppTest() {
    @get:Rule
    val compose = createEmptyComposeRule()

    private fun activityWith(biometricsAvailable: Boolean): FragmentActivity {
        val activity = buildActivity(FragmentActivity::class.java).setup().get()
        activity.simulateBiometrics(biometricsAvailable)
        return activity
    }

    @Test
    fun `the lock is available only when the phone can authenticate`() {
        assertTrue(biometricAvailable(activityWith(biometricsAvailable = true)))
        assertFalse(biometricAvailable(activityWith(biometricsAvailable = false)))
    }

    @Test
    fun `when nothing can authenticate the prompt reports success at once so the user is not locked out`() {
        val results = mutableListOf<Boolean>()

        promptUnlock(activityWith(biometricsAvailable = false)) { results += it }

        assertEquals(listOf(true), results)
    }

    @Test
    fun `when authentication is possible the prompt waits for the user instead of unlocking`() {
        val results = mutableListOf<Boolean>()

        promptUnlock(activityWith(biometricsAvailable = true)) { results += it }

        assertTrue("no result may be reported before the user authenticates: $results", results.isEmpty())
    }

    @Test
    fun `when the biometric prompt cannot serve a secure phone the screen lock is confirmed and RESULT_OK unlocks`() {
        val activity = activityWith(biometricsAvailable = false)
        activity.simulateScreenLock(true)
        val results = mutableListOf<Boolean>()

        promptUnlock(activity) { results += it }

        val started = shadowOf(activity).nextStartedActivityForResult
        assertNotNull("the confirm-credential screen is started for a result", started)
        assertTrue(started.intent.action.orEmpty().contains("CONFIRM_DEVICE_CREDENTIAL"))
        assertTrue("nothing is reported before the user answers", results.isEmpty())

        shadowOf(activity).receiveResult(started.intent, Activity.RESULT_OK, null)

        assertEquals(listOf(true), results)
    }

    @Test
    fun `backing out of the screen lock confirmation keeps the app locked`() {
        val activity = activityWith(biometricsAvailable = false)
        activity.simulateScreenLock(true)
        val results = mutableListOf<Boolean>()

        promptUnlock(activity) { results += it }
        val started = shadowOf(activity).nextStartedActivityForResult
        shadowOf(activity).receiveResult(started.intent, Activity.RESULT_CANCELED, null)

        assertEquals(listOf(false), results)
    }

    /** Who is handed the phone back reads what the unlock is for, in the app's language, on the phone's own PIN screen too. */
    @Test
    fun `an unlock that turns App lock off says so, every other one opens the app`() {
        for (biometrics in listOf(true, false)) {
            val activity = activityWith(biometrics)
            activity.simulateScreenLock(true)
            val asked = { turnsOff: Boolean ->
                promptUnlock(activity, turnsOff) {}
                if (biometrics) wordsOfTheFingerprintPrompt(activity) else wordsOfThePinScreen(activity)
            }
            speak("en")
            assertEquals(listOf("Unlock EchoLedger", "Your recordings and transcripts are protected"), asked(false))
            assertEquals(listOf("Turn off App lock", null), asked(true))
            speak("ur")
            assertEquals(listOf("ایپ لاک آف کریں", null), asked(true))
        }
    }

    private fun speak(language: String) {
        runBlocking { app.graph.settings.update { it.copy(appLanguage = language) } }
        pumpUntil(language) { app.graph.liveSettings.value?.appLanguage == language }
    }

    private fun wordsOfThePinScreen(activity: FragmentActivity): List<String?> {
        val asked = shadowOf(activity).nextStartedActivityForResult.intent
        return listOf(asked.getStringExtra("android.app.extra.TITLE"), asked.getStringExtra("android.app.extra.DESCRIPTION"))
    }

    /** androidx.biometric keeps what it shows in a model of its own. */
    private fun wordsOfTheFingerprintPrompt(activity: FragmentActivity): List<String?> {
        val model = Class.forName("androidx.biometric.BiometricViewModel").asSubclass(ViewModel::class.java)
        val shown = ViewModelProvider(activity)[model]
        return listOf("getTitle", "getSubtitle").map { name ->
            model.getDeclaredMethod(name).apply { isAccessible = true }.invoke(shown)?.toString()
        }
    }

    /**
     * Android may end the app behind the phone's own PIN screen. The PIN then answers a question that nobody waits for any more,
     * and the library keeps that yes, while the new process begins to count at nothing again.
     */
    @Test
    fun `a PIN entered for a process that is gone answers no question of the next one`() {
        val controller = buildActivity(FragmentActivity::class.java).setup()
        controller.get().simulateBiometrics(false)
        controller.get().simulateScreenLock(true)
        val counted = countersOfThePrompt()
        promptUnlock(controller.get()) {}
        val before = shadowOf(controller.get()).nextStartedActivityForResult

        controller.recreate()
        counted.forEach { (counter, value) -> counter.set(value) }
        controller.get().activityResultRegistry.dispatchResult(before.requestCode, Activity.RESULT_OK, null)

        val results = mutableListOf<Boolean>()
        promptUnlock(controller.get()) { results += it }
        assertEquals("nobody has entered a PIN for this one", emptyList<Boolean>(), results)
        val now = shadowOf(controller.get()).nextStartedActivityForResult
        assertNotNull("so the phone asks", now)

        shadowOf(controller.get()).receiveResult(now.intent, Activity.RESULT_CANCELED, null)
        assertEquals("and only its own answer counts", listOf(false), results)
    }

    /** Whatever the prompt counts in this process, with its value now. */
    private fun countersOfThePrompt(): Map<AtomicInteger, Int> =
        Class.forName("com.echoledger.mobile.ui.BiometricLockKt").declaredFields.filter { it.type == AtomicInteger::class.java }
            .associate { field ->
                field.isAccessible = true
                (field.get(null) as AtomicInteger).let { it to it.get() }
            }

    @Test
    fun `availability follows the screen lock when the biometric prompt cannot serve`() {
        val activity = activityWith(biometricsAvailable = false)

        activity.simulateScreenLock(true)
        assertTrue(biometricAvailable(activity))

        activity.simulateScreenLock(false)
        assertFalse(biometricAvailable(activity))
    }

    @Test
    fun `the cover names the app and offers an Unlock button`() {
        var taps = 0
        activityWith(biometricsAvailable = true).setContent { EchoLedgerTheme { LockScreen(onUnlock = { taps++ }) } }

        compose.onNodeWithText("EchoLedger is locked").assertIsDisplayed()
        compose.onNodeWithText("Unlock with your fingerprint, face or device PIN.").assertIsDisplayed()
        compose.onNodeWithContentDescription("Unlock").performClick()
        compose.onNodeWithContentDescription("Unlock").performClick()

        assertEquals(2, taps)
    }
}
