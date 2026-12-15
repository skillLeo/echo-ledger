package com.echoledger.mobile.ui.v2

import android.content.Intent
import androidx.compose.foundation.layout.Column
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.StorageAddonDto
import com.echoledger.mobile.data.StorageInfoDto
import com.echoledger.mobile.data.StoragePlanDto
import com.echoledger.mobile.net.StorageWatch
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.components.LocalHeaderBanner
import com.echoledger.mobile.ui.v2.storage.StorageHost
import com.echoledger.mobile.ui.v2.storage.StorageOverview
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * Get more storage on the banner, the full sheet and the page (STO-D): the website's page in the browser when the
 * storage answer gives one on the signed-in server, else the app's own upgrade; the running add-ons under Extra storage.
 */
class StorageGetMoreScreenTest : ScreenTest() {
    private val gb = StorageRules.GB
    private val link = "https://echo.example/app/settings/storage/more"

    private fun info(level: String, getMore: String?) = StorageInfoDto(
        usedBytes = 2 * gb,
        totalBytes = 2 * gb,
        freeBytes = 0,
        level = level,
        plan = StoragePlanDto("pro", "Pro", 2 * gb),
        addonsAllowed = true,
        fullDeviceDays = 7,
        getMoreUrl = getMore
    )

    private var inApp = 0

    /** The host over a page that draws the header's banner (as EchoTopBar does); the full sheet only when [sheets]. */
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

    private fun opened(): Intent? = shadowOf(app).nextStartedActivity

    private fun assertBrowser(started: Intent?) {
        assertEquals(Intent.ACTION_CHOOSER, started?.action)
        @Suppress("DEPRECATION")
        val view = started!!.getParcelableExtra<Intent>(Intent.EXTRA_INTENT)!!
        assertEquals(Intent.ACTION_VIEW, view.action)
        assertEquals(link, view.dataString)
    }

    @Test
    fun `the banner's Get more storage opens the website's page when the answer gives one`() {
        StorageWatch.take(app, info("urgent", link))
        host(sheets = false, withBanner = true)
        compose.onNodeWithText("Get more storage").performClick()
        assertBrowser(opened())
        assertEquals("not the app's own upgrade", 0, inApp)
    }

    @Test
    fun `without a page the banner keeps the app's own upgrade`() {
        StorageWatch.take(app, info("urgent", null))
        host(sheets = false, withBanner = true)
        compose.onNodeWithText("Get more storage").performClick()
        assertEquals(1, inApp)
        assertNull(opened())
    }

    @Test
    fun `the full sheet's Get more storage opens the website's page too`() {
        StorageWatch.take(app, info("full", link))
        host(sheets = true, withBanner = false)
        compose.onNodeWithText("Get more storage").performClick()
        assertBrowser(opened())
        assertEquals(0, inApp)
    }

    @Test
    fun `the page lists the running add-ons under Extra storage, each with its end`() {
        val running = info("ok", link).copy(
            totalBytes = 7 * gb,
            addonBytes = 5 * gb,
            addons = listOf(
                StorageAddonDto(
                    id = 7,
                    name = "+5 GB",
                    bytes = 5 * gb,
                    period = "month",
                    startsAt = "2026-12-15T10:00:00+00:00",
                    endsAt = "2027-01-15T10:00:00+00:00"
                )
            )
        )
        show { EchoV2Theme(darkTheme = false) { Column { StorageOverview(running, null, {}, {}) } } }
        compose.waitForIdle()
        assertTrue(compose.onAllNodesWithText("Extra storage").fetchSemanticsNodes().isNotEmpty())
        assertTrue(compose.onAllNodesWithText("Until 15 Jan 2027", substring = true).fetchSemanticsNodes().isNotEmpty())
        assertTrue(compose.onAllNodesWithText("+5 GB", substring = true).fetchSemanticsNodes().isNotEmpty())
    }
}
