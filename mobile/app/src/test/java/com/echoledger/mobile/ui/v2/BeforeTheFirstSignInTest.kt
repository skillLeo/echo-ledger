package com.echoledger.mobile.ui.v2

import android.Manifest
import android.app.NotificationManager
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.recording.LiveRecording
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.recording.RunningCall
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.peekRecording
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.testsupport.signOutLocally
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.ui.v2.activity.ActivityActions
import com.echoledger.mobile.ui.v2.activity.V2ActivityScreen
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * A phone on which nobody has ever been signed in: what it recorded is of whoever holds it, with its words, its names and every
 * button. From the first sign-in on it is that account's, and says nothing any more while nobody is signed in.
 */
class BeforeTheFirstSignInTest : ScreenTest() {
    private val sentence = "This recording may have been made with another account. You can keep it or delete it."

    private fun shown(words: String) = compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().size

    private fun buttons(words: String) = compose.onAllNodes(hasText(words) and hasClickAction()).fetchSemanticsNodes().size

    private fun notice(): String {
        val shade = app.getSystemService(NotificationManager::class.java)
        shade.cancelAll()
        Notifications.showSaveDecision(app, app.peekRecording("one")!!, clientName = null)
        return shade.activeNotifications.single().notification.extras.getCharSequence("android.text").toString()
    }

    @Test
    fun theFirstCallsAreOnesOwnUntilAnAccountIsKnown() {
        server.on(FakeServer.ANY, ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        shadowOf(app).grantPermissions(Manifest.permission.POST_NOTIFICATIONS)
        Notifications.createChannels(app)
        for (id in listOf("one", "two")) app.storeRecording(id = id, state = "pending_decision", callerName = "Sample Caller")
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2ActivityScreen(vm, ActivityActions(onOpenRecording = {}, onFix = {}, onOpenUntranscribed = {}))
                }
            }
        }
        vm.reloadLocal()
        pumpUntil("both calls, by their caller") { shown("Sample Caller") == 2 }
        assertEquals("nothing about another account", 0, shown(sentence))
        assertEquals("and the buttons for both", 1 to 1, buttons("Delete all") to buttons("Save all as audio only"))
        assertTrue(notice(), "Sample Caller" in notice())
        val named = vm.setPendingTitle("one", "My first call")
        pumpUntil("it can be named") { named.isCompleted && shown("My first call") == 1 }

        // A call that runs names its caller too, and goes on doing it for the person who signs in meanwhile.
        try {
            RecordingService.live.value = LiveRecording(active = true, who = "Sample Caller")
            Thread.sleep(300)
            assertTrue(RunningCall.namesCaller.value)
            runBlocking { app.signInLocally(server, "owner@example.test", "1|eld_first") }
            pumpUntil("the account to be known") { vm.settings.value.paired }
            compose.waitForIdle()
            assertEquals("theirs as before", listOf(1, 1, 0), listOf("My first call", "Sample Caller", sentence).map(::shown))
            assertTrue(RunningCall.namesCaller.value)

            runBlocking { app.signOutLocally() }
            pumpUntil("nobody is signed in: no words") { shown(sentence) == 2 }
            pumpUntil("nor the caller's name") { !RunningCall.namesCaller.value }
        } finally {
            RecordingService.live.value = LiveRecording()
        }
        assertEquals(0 to 0, shown("My first call") to shown("Sample Caller"))
        assertEquals(0 to 0, buttons("Delete all") to buttons("Save all as audio only"))
        assertTrue(notice(), "Sample Caller" !in notice() && "My first call" !in notice())
        assertNull("nothing of it is changed", app.peekRecording("one")!!.owner)
    }
}
