package com.echoledger.mobile.share

import android.content.Intent
import android.os.Bundle
import androidx.compose.ui.test.junit4.createEmptyComposeRule
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.simulateBiometrics
import com.echoledger.mobile.testsupport.simulateScreenLock
import com.echoledger.mobile.ui.LockAfter
import java.time.Duration
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.robolectric.android.controller.ActivityController
import org.robolectric.shadows.ShadowSystemClock

/**
 * Sharing into Call Assistant with the app lock on: the unlock is kept in memory only, through a configuration change;
 * a new process asks again, and so does coming back after Lock after, also when the sheet was made again meanwhile.
 */
class ShareIntoPrepLockTest : AppTest() {
    /** The sheet's composition runs as in the other lock tests: its popup's endless frames never hold the looper. */
    @get:Rule
    val compose = createEmptyComposeRule()

    private var prompts = 0

    /** The person's answer; null leaves the prompt up (the system unlock screen still showing). */
    private var answer: Boolean? = true
    private val prompt = ShareIntoPrepActivity.prompt

    @Before
    fun lockOn() {
        ShareIntoPrepActivity.prompt = { _, done ->
            prompts++
            answer?.let(done)
        }
        app.simulateBiometrics(true)
        runBlocking {
            app.pairLocally(server)
            app.graph.settings.update { it.copy(appLockEnabled = true, lockAfterMs = LockAfter.ONE_MINUTE) }
        }
    }

    @After
    fun promptBack() {
        ShareIntoPrepActivity.prompt = prompt
    }

    private fun shared() = Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, "The job: senior designer")

    private fun open(saved: Bundle? = null): ActivityController<ShareIntoPrepActivity> {
        val controller = buildActivity(ShareIntoPrepActivity::class.java, shared())
        if (saved == null) controller.setup() else controller.setup(saved)
        return controller
    }

    private fun shown(controller: ActivityController<ShareIntoPrepActivity>, asked: Int) =
        pumpUntil("the sheet after $asked unlock(s)") { prompts == asked && controller.get().sheetShown }

    @Test
    fun `a configuration change keeps the unlock`() {
        val sheet = open()
        shown(sheet, asked = 1)
        // Made again, as for dark mode or a new text size (a turn of the phone it takes without being made again).
        sheet.recreate()
        shown(sheet, asked = 1)
        assertEquals("not asked again", 1, prompts)
    }

    @Test
    fun `made again from its saved state in a new process, it asks again`() {
        val first = open()
        shown(first, asked = 1)
        val saved = Bundle()
        first.saveInstanceState(saved).pause().stop().destroy()
        // A new process: the saved state comes back, the unlock in memory does not.
        val again = open(saved)
        shown(again, asked = 2)
        assertEquals(2, prompts)
    }

    @Test
    fun `made again while away longer than Lock after, it asks again when it comes back`() {
        val sheet = open()
        shown(sheet, asked = 1)
        sheet.pause().stop()
        ShadowSystemClock.advanceBy(Duration.ofMinutes(2))
        // Dark mode changed meanwhile: the sheet is made again as it comes back, before it has read the settings.
        sheet.recreate()
        sheet.restart().start().resume()
        shown(sheet, asked = 2)
        assertEquals(2, prompts)
    }

    @Test
    fun `with a PIN, pattern or password, made again while the unlock screen is up, it asks again`() {
        app.simulateBiometrics(false)
        app.simulateScreenLock(true)
        answer = null
        val sheet = open()
        pumpUntil("asked") { prompts == 1 }
        assertFalse("nothing shown before the unlock", sheet.get().sheetShown)
        // Dark mode changed while the system unlock screen showed: its answer is lost with the sheet that opened it.
        answer = true
        sheet.recreate()
        shown(sheet, asked = 2)
        assertEquals(2, prompts)
    }

    @Test
    fun `back from the background after Lock after it asks again, and a cancelled unlock closes it`() {
        val sheet = open()
        shown(sheet, asked = 1)
        sheet.pause().stop()
        ShadowSystemClock.advanceBy(Duration.ofSeconds(30))
        sheet.restart().start().resume()
        shown(sheet, asked = 1)

        sheet.pause().stop()
        ShadowSystemClock.advanceBy(Duration.ofMinutes(2))
        answer = false
        sheet.restart().start().resume()
        pumpUntil("asked again") { prompts == 2 }
        assertTrue("cancelled: closed, nothing shown", sheet.get().isFinishing && !sheet.get().sheetShown)
    }
}
