package com.echoledger.mobile.net

import android.Manifest
import android.app.Notification
import android.app.NotificationManager
import android.content.Intent
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.core.NotifyCategory
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.StorageInfoDto
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.pairLocally
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * Get more storage (STO-D, contract 2.0.0-an): `GET /api/v1/storage` says where it opens on the website
 * (`get_more_url`) and which add-ons are running (`addons`). The link is followed only on the signed-in server.
 */
class StorageGetMoreTest : AppTest() {
    private val gb = StorageRules.GB

    @Before
    fun pair() {
        shadowOf(app).grantPermissions(Manifest.permission.POST_NOTIFICATIONS)
        runBlocking { app.pairLocally(server) }
        Notifications.createChannels(app)
    }

    private fun answer(link: String) = FakeServer.json(
        200,
        """{"data":{"used_bytes":1932735283,"total_bytes":7516192768,"level":"ok","full_device_days":7,
        "plan":{"key":"pro","name":"Pro","storage_bytes":2147483648},"addon_bytes":5368709120,"addons_allowed":true,
        "addons":[{"id":7,"name":"+5 GB","bytes":5368709120,"period":"month",
                   "starts_at":"2026-12-15T10:00:00+00:00","ends_at":"2027-01-15T10:00:00+00:00"}],
        "get_more_url":"$link"}}"""
    )

    @Test
    fun `the running add-ons are read, and the website's page only on the signed-in server`() {
        val own = server.baseUrl.trimEnd('/') + "/app/settings/storage/more"
        server.on("GET", "/api/v1/storage", answer(own))
        val read = runBlocking { StorageWatch.refresh(app) }!!
        assertEquals(own, read.getMoreUrl)
        val addon = read.addons.single()
        assertEquals("+5 GB", addon.name)
        assertEquals(5 * gb, addon.bytes)
        assertEquals("2027-01-15T10:00:00+00:00", addon.endsAt)

        server.on("GET", "/api/v1/storage", answer("https://elsewhere.example/app/settings/storage/more"))
        assertNull("another host is never opened", runBlocking { StorageWatch.refresh(app) }!!.getMoreUrl)
    }

    private fun lastNotice(): Notification = shadowOf(app.getSystemService(NotificationManager::class.java)).allNotifications.last()

    private fun action(n: Notification, title: String) = n.actions.single { it.title.toString() == title }

    @Test
    fun `a storage notification's Get more storage opens the website's page, or the app's plan without one`() {
        val link = server.baseUrl.trimEnd('/') + "/app/settings/storage/more"
        val full = StorageInfoDto(usedBytes = 2 * gb, totalBytes = 2 * gb, level = "full", fullDeviceDays = 0)
        StorageWatch.take(app, full.copy(addonsAllowed = true, getMoreUrl = link))
        Notifications.storageNotRecorded(app)
        val browser = shadowOf(action(lastNotice(), "Get more storage").actionIntent).savedIntent
        assertEquals(Intent.ACTION_CHOOSER, browser.action)
        @Suppress("DEPRECATION")
        val view = browser.getParcelableExtra<Intent>(Intent.EXTRA_INTENT)!!
        assertEquals(Intent.ACTION_VIEW, view.action)
        assertEquals(link, view.dataString)

        StorageWatch.take(app, full)
        Notifications.storageNotRecorded(app)
        val inApp = shadowOf(action(lastNotice(), "Upgrade").actionIntent).savedIntent
        assertEquals(MainActivity.OPEN_SETTINGS_PREFIX + "plan", inApp.getStringExtra(MainActivity.EXTRA_OPEN))
    }

    private fun alert(key: String) = Notifications.activity(
        app,
        key,
        "Storage is full",
        "New recordings stay on this phone.",
        null,
        category = NotifyCategory.STORAGE,
        opens = MainActivity.OPEN_STORAGE
    )

    @Test
    fun `the Activity storage alert has the same Get more storage, or Upgrade, as the other storage notifications`() {
        val link = server.baseUrl.trimEnd('/') + "/app/settings/storage/more"
        val full = StorageInfoDto(usedBytes = 2 * gb, totalBytes = 2 * gb, level = "full", fullDeviceDays = 0)
        StorageWatch.take(app, full.copy(addonsAllowed = true, getMoreUrl = link))
        alert("a1")
        val browser = shadowOf(action(lastNotice(), "Get more storage").actionIntent).savedIntent
        assertEquals(Intent.ACTION_CHOOSER, browser.action)
        @Suppress("DEPRECATION")
        assertEquals(link, browser.getParcelableExtra<Intent>(Intent.EXTRA_INTENT)!!.dataString)

        StorageWatch.take(app, full)
        alert("a2")
        val inApp = shadowOf(action(lastNotice(), "Upgrade").actionIntent).savedIntent
        assertEquals(MainActivity.OPEN_SETTINGS_PREFIX + "plan", inApp.getStringExtra(MainActivity.EXTRA_OPEN))

        StorageWatch.take(app, full.copy(totalBytes = null))
        alert("a3")
        assertTrue("Unlimited: none", lastNotice().actions.isNullOrEmpty())
        Notifications.activity(app, "a4", "Transcript ready", "Karachi Cargo", "s1", category = NotifyCategory.TRANSCRIPTION)
        assertTrue("other kinds: none", lastNotice().actions.isNullOrEmpty())
    }
}
