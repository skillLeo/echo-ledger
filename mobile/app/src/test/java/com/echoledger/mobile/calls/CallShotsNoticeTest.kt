package com.echoledger.mobile.calls

import android.app.Notification
import android.app.NotificationManager
import android.net.Uri
import androidx.core.app.NotificationCompat
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.FeatureDto
import com.echoledger.mobile.notify.AfterCallNotice
import com.echoledger.mobile.overlay.AfterCallBar
import com.echoledger.mobile.overlay.DecisionPopup
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.peekRecording
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.shadows.ShadowSettings

/**
 * MOM-03: after a call with pictures taken during it, the after-call notification says "2 screenshots from this call"
 * and offers Add screenshots (in "Always …"'s place: three actions at most). Add never adds by itself: once
 * unlocked it opens the app with the call's pictures in the review sheet, and only those picked there are remembered, the
 * notification then saying they will be added. It never asks for photo access; a plan without screen moments offers none.
 */
class CallShotsNoticeTest : AppTest() {
    @Before
    fun flagOn() {
        ShadowSettings.setCanDrawOverlays(true)
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        com.echoledger.mobile.notify.Notifications.createChannels(app)
        runBlocking {
            app.pairLocally(server)
            app.graph.settings.update {
                it.copy(callChoiceHintShown = true, uiFlags = it.uiFlags + (CallChoice.NOTIFY_FLAG to true))
            }
        }
        pumpUntil("the app sees the flag") { app.graph.liveSettings.value?.uiFlags?.get(CallChoice.NOTIFY_FLAG) == true }
        CallPictures.ours = CallShots { id ->
            if (id != "call-1") {
                emptyList()
            } else {
                listOf(1, 2).map { CallShot(Uri.parse("file:///shots/$it.png"), START + it * 10_000L, it * 10_000L) }
            }
        }
    }

    @After
    fun close() {
        CallPictures.ours = CallShots { emptyList() }
        AfterCallActions.drainForTest()
        shadowOf(android.os.Looper.getMainLooper()).idle()
        AfterCallBar.hide()
        DecisionPopup.resetForTest()
        DecisionPopup.drainForTest()
        AfterCallNotice.resetForTest(app)
    }

    private fun manager() = shadowOf(app.getSystemService(NotificationManager::class.java))

    private fun noticeOf(id: String = "call-1"): Notification? = manager().getNotification(id.hashCode())

    private fun actions(n: Notification?) = n?.actions.orEmpty().map { it.title.toString() }

    private fun big(n: Notification?) = n?.extras?.getCharSequence(NotificationCompat.EXTRA_BIG_TEXT)?.toString().orEmpty()

    private fun asked(id: String = "call-1"): Notification {
        val rec = app.storeRecording(
            id = id,
            state = "pending_decision",
            sourceApp = "whatsapp",
            startedAt = "2023-11-14T22:13:20Z",
            durationMs = 158_000
        )
        PostCallPrompt.show(app, rec, "dark")
        pumpUntil("$id asked in the shade") { noticeOf(id) != null }
        return noticeOf(id)!!
    }

    @Test
    fun aCallWithScreenshotsSaysHowManyAndOffersAddInAlwayssPlace() {
        // Calls answered alike: "Always transcribe" would be offered now.
        runBlocking {
            app.graph.settings.update { s ->
                (1..CallChoice.ALWAYS_AFTER).fold(s) { acc, _ -> CallChoice.afterPick(acc, CallChoice.Pick.TRANSCRIBE) }
            }
        }
        assertTrue(CallChoice.alwaysOffer(runBlocking { app.graph.settings.current() }) != null)
        val notice = asked()
        assertEquals(listOf("Transcribe", "Delete", "Add screenshots"), actions(notice))
        assertTrue(big(notice), big(notice).contains("2 screenshots from this call"))
        // The pictures leave the phone: from the lock screen, only once it is unlocked.
        assertTrue("Add asks to unlock", notice.actions.first { it.title.toString() == "Add screenshots" }.isAuthenticationRequired)
        assertFalse("the call's own answers don't", notice.actions.first { it.title.toString() == "Transcribe" }.isAuthenticationRequired)
    }

    @Test
    fun addOpensTheCallsPicturesToPickFromAndAddsNothingByItself() {
        val notice = asked()
        val add = notice.actions.first { it.title.toString() == "Add screenshots" }.actionIntent
        // A screenshot taken during a call can be anything: Add opens the app on the call's pictures.
        val opens = shadowOf(add)
        assertTrue("Add opens the app", opens.isActivityIntent)
        assertEquals(MainActivity::class.java.name, opens.savedIntent.component?.className)
        assertEquals(MainActivity.OPEN_CALL_SHOTS_PREFIX + "call-1", opens.savedIntent.getStringExtra(MainActivity.EXTRA_OPEN))
        add.send()
        shadowOf(android.os.Looper.getMainLooper()).idle()
        assertNull("nothing is added by the tap itself", CallShotsStore.wanted(app, "call-1"))
        assertTrue(big(noticeOf()).contains("2 screenshots from this call"))
        // The review sheet's Add 1 (one left out): only that picture is remembered for the call, and the notification
        // says it will be added.
        val rec = app.peekRecording("call-1")!!
        val picked = AddScreenshotsWorker.pictures(app, rec).take(1)
        runBlocking { AddScreenshotsWorker.want(app, rec, picked) }
        val wanted = CallShotsStore.wanted(app, "call-1")!!
        assertEquals(START to 158_000L, wanted.startMs to wanted.durationMs)
        assertEquals(listOf("file:///shots/1.png"), wanted.shots.map { it.uri.toString() })
        pumpUntil("said") { big(noticeOf()).contains("1 screenshot will be added to the recording") }
        assertEquals("the call is still asked about", listOf("Transcribe", "Delete"), actions(noticeOf()))
        assertEquals("pending_decision", app.peekRecording("call-1")?.state)
    }

    @Test
    fun aCallWithoutPicturesOffersNone() {
        val plain = asked("call-2")
        assertEquals(listOf("Transcribe", "Delete"), actions(plain))
        assertFalse(big(plain).contains("screenshot"))
    }

    @Test
    fun aPlanWithoutScreenMomentsOffersNone() {
        val without = PlanState(features = mapOf("screen_moments" to FeatureDto(false, "Screen moments")))
        runBlocking { app.graph.settings.update { it.copy(plan = without) } }
        pumpUntil("the plan") { app.graph.liveSettings.value?.plan?.allows("screen_moments") == false }
        val notice = asked()
        assertEquals(listOf("Transcribe", "Delete"), actions(notice))
        assertFalse(big(notice).contains("screenshot"))
    }

    private companion object {
        /** 2023-11-14T22:13:20Z. */
        const val START = 1_700_000_000_000L
    }
}
