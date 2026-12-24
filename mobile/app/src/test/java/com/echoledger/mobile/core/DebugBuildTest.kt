package com.echoledger.mobile.core

import com.echoledger.mobile.BuildConfig
import com.echoledger.mobile.testsupport.AppTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * After 2.2.0 a debug build is its own app beside the release one (mobile/RELEASE.md, "Testing beside the release
 * app"): its own package, so a debug-signed build never replaces or reads the release app, and its own name on the
 * home screen. Unit tests run on debug builds only.
 */
class DebugBuildTest : AppTest() {
    @Test
    fun `a debug build is its own app with its own name`() {
        assertTrue(BuildConfig.DEBUG)
        assertEquals("com.echoledger.mobile.debug", BuildConfig.APPLICATION_ID)
        assertEquals(BuildConfig.APPLICATION_ID, app.packageName)
        assertEquals("EchoLedger Debug", app.applicationInfo.loadLabel(app.packageManager).toString())
    }
}
