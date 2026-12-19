package com.echoledger.mobile.overlay

import android.content.Intent
import android.os.Looper
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.translate.LiveTranslateService
import com.echoledger.mobile.ui.v2.assist.AssistAdapter
import com.echoledger.mobile.ui.v2.assist.FixtureAssistAdapter
import java.time.Duration
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.MutableStateFlow
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Robolectric.buildService
import org.robolectric.Shadows.shadowOf
import org.robolectric.shadows.ShadowSettings

/**
 * CA-A4 through the real paths that end a choice: a Visible choice lasts until its window closes or its call or session
 * ends, and never carries into the next one (the recording's own paths are in RecordingServiceTest).
 */
class ShareResetPathsTest : AppTest() {
    private val scope = CoroutineScope(SupervisorJob())

    @Before
    fun allowOverlays() = ShadowSettings.setCanDrawOverlays(true)

    @After
    fun stop() {
        scope.cancel()
        AssistCardWindow.hide()
        ShareGuard.resetForTest()
    }

    private fun idle(ms: Long) = shadowOf(Looper.getMainLooper()).idleFor(Duration.ofMillis(ms))

    @Test
    fun `a Live Assist session that ends takes its Visible choice with it at once, and the next session starts Private`() {
        val sessions = MutableStateFlow<AssistAdapter?>(null)
        AssistCardWindow.follow(app, scope, sessions)
        val first = FixtureAssistAdapter(meetingType = null, stepMs = 0)
        sessions.value = first
        idle(50)
        assertEquals(first, AssistCardWindow.showing)
        ShareGuard.toggleCapture(LiveWindow.ASSIST)
        assertFalse("Visible in this session", ShareGuard.hides(LiveWindow.ASSIST))

        sessions.value = null
        idle(50)
        assertTrue("Private at once, while the ended card still shows", ShareGuard.hides(LiveWindow.ASSIST))
        assertEquals("the ended card stays a moment", first, AssistCardWindow.showing)

        // A new session within the ended card's moment: Private, whatever the last one chose.
        ShareGuard.toggleCapture(LiveWindow.ASSIST)
        val second = FixtureAssistAdapter(meetingType = null, stepMs = 0)
        sessions.value = second
        idle(50)
        assertEquals(second, AssistCardWindow.showing)
        assertTrue("the new session starts Private", ShareGuard.hides(LiveWindow.ASSIST))
    }

    @Test
    fun `the same session shown again keeps its choice`() {
        val session = FixtureAssistAdapter(meetingType = null, stepMs = 0)
        assertTrue(AssistCardWindow.show(app, session))
        ShareGuard.toggleCapture(LiveWindow.ASSIST)
        AssistCardWindow.hide() // taken away for a moment (the app in front), then back
        assertTrue(AssistCardWindow.show(app, session))
        assertFalse(ShareGuard.hides(LiveWindow.ASSIST))
    }

    @Test
    fun `stopping Live Translate ends its Visible choice, and the next start is Private`() {
        val service = buildService(LiveTranslateService::class.java, Intent(app, LiveTranslateService::class.java)).create().get()
        ShareGuard.toggleCapture(LiveWindow.TRANSLATE)
        assertFalse(ShareGuard.hides(LiveWindow.TRANSLATE))
        service.onStartCommand(Intent(app, LiveTranslateService::class.java).setAction(LiveTranslateService.ACTION_STOP), 0, 1)
        assertTrue(ShareGuard.hides(LiveWindow.TRANSLATE))
    }
}
