package com.echoledger.mobile.ui.v2

import android.app.NotificationChannel
import android.app.NotificationManager
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.state.ToggleableState
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performSemanticsAction
import com.echoledger.mobile.core.NotifyCategory
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.NotificationsSection
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.NotificationsPage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * P-133: Settings → Notifications and Android's own settings agree both ways, on both designs. Off in the app takes the
 * kind's channel away; off in Android shows the app's switch off, and switching it on opens Android's page for it.
 */
class NotificationSwitchesTest : ScreenTest() {
    private val manager get() = app.getSystemService(NotificationManager::class.java)

    private fun showPage(v2: Boolean) = show {
        val settings by vm.settings.collectAsState()
        if (v2) {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    NotificationsPage(settings, vm::updateSettings, highlight = null, onBack = {})
                }
            }
        } else {
            androidx.compose.foundation.layout.Column(
                androidx.compose.ui.Modifier.verticalScroll(androidx.compose.foundation.rememberScrollState())
            ) { NotificationsSection(settings) { vm.updateSettings(it) } }
        }
    }

    private fun switchOf(title: String): Int {
        val i = compose.onAllNodes(isToggleable(), useUnmergedTree = true).fetchSemanticsNodes().indexOfFirst {
            ParityKit.nameOf(it) ==
                title
        }
        assertTrue("no switch $title", i >= 0)
        return i
    }

    private fun isOn(title: String): Boolean {
        val node = compose.onAllNodes(isToggleable(), useUnmergedTree = true).fetchSemanticsNodes()[switchOf(title)]
        return node.config[SemanticsProperties.ToggleableState] == ToggleableState.On
    }

    private fun flip(title: String) {
        val node = compose.onAllNodes(isToggleable(), useUnmergedTree = true)[switchOf(title)]
        runCatching { node.performScrollTo() }
        node.performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    private fun bothWays(v2: Boolean) {
        Notifications.createChannels(app)
        // Sharing switched off in Android's own settings.
        manager.createNotificationChannel(
            NotificationChannel(NotifyCategory.SHARING.channelId, "Sharing", NotificationManager.IMPORTANCE_NONE)
        )
        showPage(v2)
        compose.waitForIdle()

        assertEquals("off in Android shows off here", false, isOn("Sharing"))
        assertEquals(true, isOn("Uploads"))

        // Switching it on: Android's page for that channel, where only the person can unblock it.
        flip("Sharing")
        val opened = generateSequence { shadowOf(app).nextStartedActivity }.lastOrNull()
        assertEquals(android.provider.Settings.ACTION_CHANNEL_NOTIFICATION_SETTINGS, opened?.action)
        assertEquals(NotifyCategory.SHARING.channelId, opened?.getStringExtra(android.provider.Settings.EXTRA_CHANNEL_ID))

        // Off in the app: Android no longer has the channel. On again: it is back with the same id.
        flip("Uploads")
        // The setting is saved first; the app then takes the channel away on its own coroutine (EchoLedgerApp, P-133).
        pumpUntil("uploads off, its channel gone") {
            "uploads" in vm.settings.value.notifyOff && manager.getNotificationChannel(NotifyCategory.UPLOADS.channelId) == null
        }
        assertNull(manager.getNotificationChannel(NotifyCategory.UPLOADS.channelId))
        assertEquals(false, isOn("Uploads"))
        // No channel for a test or a sound while it is off here.
        compose.onAllNodes(hasContentDescription("Test Uploads"), useUnmergedTree = true).onFirst().assertIsNotEnabled()
        compose.onAllNodes(hasContentDescription("Sound and vibration for Uploads"), useUnmergedTree = true).onFirst().assertIsNotEnabled()
        flip("Uploads")
        pumpUntil("uploads on, its channel back") {
            "uploads" !in vm.settings.value.notifyOff && manager.getNotificationChannel(NotifyCategory.UPLOADS.channelId) != null
        }
        assertNotNull(manager.getNotificationChannel(NotifyCategory.UPLOADS.channelId))
        assertEquals(true, isOn("Uploads"))
        compose.onAllNodes(hasContentDescription("Test Uploads"), useUnmergedTree = true).onFirst().assertIsEnabled()
        compose.onAllNodes(hasContentDescription("Sound and vibration for Uploads"), useUnmergedTree = true).onFirst().assertIsEnabled()
        assertNull("nothing to allow in Android", generateSequence { shadowOf(app).nextStartedActivity }.lastOrNull())
    }

    @Test
    fun `the new design's switches and Android agree both ways`() = bothWays(v2 = true)

    @Test
    fun `today's switches and Android agree both ways`() = bothWays(v2 = false)
}
