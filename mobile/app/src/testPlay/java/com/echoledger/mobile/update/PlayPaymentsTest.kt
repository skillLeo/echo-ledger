package com.echoledger.mobile.update

import android.Manifest
import android.app.Notification
import android.app.NotificationManager
import android.content.Intent
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.BuildConfig
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.core.NotifyCategory
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.StorageInfoDto
import com.echoledger.mobile.data.StoragePlanDto
import com.echoledger.mobile.net.GetMoreStorage
import com.echoledger.mobile.net.StorageWatch
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.notify.NoticeWords
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.SettingsScreen
import com.echoledger.mobile.ui.v2.components.LocalHeaderBanner
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.NotificationsPage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.storage.StorageHost
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * The Google Play build never leads to a payment outside Google Play (Play's Payments policy): Get more storage on the
 * storage banner, the full sheet and the storage notifications opens the app's own plans (no prices there), never the
 * website's page the storage answer names (`get_more_url`), and nothing sends anyone to the browser to pay. Nor do the
 * notifications about the plan speak of payments.
 */
class PlayPaymentsTest : ScreenTest() {
    private val gb = StorageRules.GB
    private val link get() = server.baseUrl.trimEnd('/') + "/app/settings/storage/more"

    private fun info(level: String) = StorageInfoDto(
        usedBytes = 2 * gb,
        totalBytes = 2 * gb,
        freeBytes = 0,
        level = level,
        plan = StoragePlanDto("pro", "Pro", 2 * gb),
        addonsAllowed = true,
        fullDeviceDays = 7,
        getMoreUrl = link
    )

    @Before
    fun notifications() {
        shadowOf(app).grantPermissions(Manifest.permission.POST_NOTIFICATIONS)
        Notifications.createChannels(app)
    }

    @Test
    fun `this build sells nothing outside Google Play`() {
        assertFalse(BuildConfig.MANUAL_PAYMENTS)
        assertFalse(com.echoledger.mobile.ui.manualPayments)
    }

    @Test
    fun `the website's storage page is never followed`() {
        assertNull(GetMoreStorage.link(info("full")))
        assertFalse("the caller runs the app's own plans", GetMoreStorage.open(app, info("full")))
        assertNull(shadowOf(app).nextStartedActivity)
    }

    private var inApp = 0

    private fun host(sheets: Boolean, withBanner: Boolean) {
        show {
            EchoV2Theme(darkTheme = false) {
                StorageHost(onGetMore = { inApp++ }, clock = { 1_000_000L }, sheetsAllowed = sheets) {
                    if (withBanner) LocalHeaderBanner.current?.invoke()
                }
            }
        }
        compose.waitForIdle()
    }

    @Test
    fun `the banner's Get more storage opens the app's plans, not the browser`() {
        StorageWatch.take(app, info("urgent"))
        host(sheets = false, withBanner = true)
        compose.onNodeWithText("Get more storage").performClick()
        assertEquals(1, inApp)
        assertNull(shadowOf(app).nextStartedActivity)
    }

    @Test
    fun `the full sheet's Get more storage opens the app's plans, not the browser`() {
        StorageWatch.take(app, info("full"))
        host(sheets = true, withBanner = false)
        compose.onAllNodesWithText("Get more storage").fetchSemanticsNodes().let { assertTrue(it.isNotEmpty()) }
        compose.onNodeWithText("Get more storage").performClick()
        assertEquals(1, inApp)
        assertNull(shadowOf(app).nextStartedActivity)
    }

    private fun lastNotice(): Notification = shadowOf(app.getSystemService(NotificationManager::class.java)).allNotifications.last()

    private fun assertOpensPlans(n: Notification) {
        val action = n.actions.single { it.title.toString() == "Get more storage" }
        val target = shadowOf(action.actionIntent).savedIntent
        assertEquals("the app, never a chooser for the browser", MainActivity::class.java.name, target.component?.className)
        assertEquals(MainActivity.OPEN_SETTINGS_PREFIX + "plan", target.getStringExtra(MainActivity.EXTRA_OPEN))
        assertFalse(target.action == Intent.ACTION_VIEW || target.action == Intent.ACTION_CHOOSER)
    }

    @Test
    fun `storage notifications' Get more storage opens the app's plans`() {
        StorageWatch.take(app, info("full"))
        Notifications.storageNotRecorded(app)
        assertOpensPlans(lastNotice())
        Notifications.activity(
            app,
            "a1",
            "Storage is full",
            "New recordings stay on this phone.",
            null,
            category = NotifyCategory.STORAGE,
            opens = MainActivity.OPEN_STORAGE
        )
        assertOpensPlans(lastNotice())
    }

    /** No word of a payment, in English or Urdu. */
    private fun assertPlanOnly(words: List<String>) = words.forEach {
        assertTrue(it, it.isNotBlank())
        assertFalse(it, it.contains("pay", ignoreCase = true) || it.contains("ادائیگی"))
    }

    @Test
    fun `the plan's notifications speak of the plan only, in Android's list and in its Test`() {
        val channel = app.getSystemService(NotificationManager::class.java).getNotificationChannel(NotifyCategory.PLAN_PAYMENTS.channelId)
        assertEquals("Plan", channel.name.toString())
        assertPlanOnly(listOf(channel.name.toString(), channel.description))
        assertTrue(Notifications.test(app, NotifyCategory.PLAN_PAYMENTS))
        val extras = lastNotice().extras
        assertPlanOnly(listOf(Notification.EXTRA_TITLE, Notification.EXTRA_TEXT).map { extras.getCharSequence(it).toString() })
        for (language in listOf("en", "ur")) {
            val res = AppWords.resources(app, language)
            assertPlanOnly(NoticeWords.channel(res, NotifyCategory.PLAN_PAYMENTS).toList())
            assertPlanOnly(NoticeWords.test(res, NotifyCategory.PLAN_PAYMENTS).toList())
        }
    }

    @Test
    fun `Settings' Notifications page names the plan, never payments`() {
        show {
            EchoV2Theme(darkTheme = false) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    NotificationsPage(AppSettings(), {}, highlight = null, onBack = {})
                }
            }
        }
        compose.onNodeWithText("Changes to your plan and when it ends").assertExists()
        compose.onAllNodesWithText("payment", substring = true, ignoreCase = true).assertCountEquals(0)
    }

    @Test
    fun `the classic Notifications page names the plan, never payments`() {
        show { SettingsScreen(vm, onSetup = {}, openPage = "notifications") }
        compose.onNodeWithText("Changes to your plan and when it ends").assertExists()
        compose.onAllNodesWithText("payment", substring = true, ignoreCase = true).assertCountEquals(0)
    }
}
