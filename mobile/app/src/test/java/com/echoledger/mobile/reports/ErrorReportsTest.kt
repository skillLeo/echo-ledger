package com.echoledger.mobile.reports

import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pumpUntil
import io.sentry.Attachment
import io.sentry.Breadcrumb
import io.sentry.Hint
import io.sentry.RequestDetails
import io.sentry.Sentry
import io.sentry.SentryEnvelope
import io.sentry.SentryEvent
import io.sentry.SentryOptions
import io.sentry.android.core.SentryAndroidOptions
import io.sentry.protocol.Device
import io.sentry.protocol.Message
import io.sentry.protocol.OperatingSystem
import io.sentry.protocol.Request
import io.sentry.protocol.User
import io.sentry.transport.ITransport
import io.sentry.transport.RateLimiter
import java.util.TimeZone
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Error reports (Settings › Privacy & data's Send error reports): nothing starts without a DSN or with the switch off,
 * a report made of real-looking data leaves without anything personal, and nothing goes once the switch is off.
 */
class ErrorReportsTest : AppTest() {
    private val dsn = "https://public@o1.ingest.de.sentry.io/2"

    /** What would have been sent: each envelope's items as text. */
    private val sent = CopyOnWriteArrayList<String>()

    private val kept = object : ITransport {
        override fun send(envelope: SentryEnvelope, hint: Hint) {
            envelope.items.forEach { sent += String(it.data, Charsets.UTF_8) }
        }

        override fun flush(timeoutMillis: Long) = Unit

        override fun getRateLimiter(): RateLimiter? = null

        override fun close(isRestarting: Boolean) = Unit

        override fun close() = Unit
    }

    private fun keepReports(options: SentryAndroidOptions) {
        options.setTransportFactory { _: SentryOptions, _: RequestDetails -> kept }
    }

    /** Settings › Privacy & data's switch, saved as the screen saves it; the app follows the saved settings. */
    private fun switch(on: Boolean) {
        runBlocking { app.graph.settings.update { it.copy(errorReports = on) } }
        pumpUntil("Send error reports $on") { ErrorReports.on == on }
    }

    @After
    fun stopReports() {
        // Off (stops and forgets), then back to the default switch without a DSN (nothing starts).
        switch(false)
        switch(true)
        Sentry.close()
    }

    @Test
    fun nothingStartsWithoutADsnOrWithTheSwitchOff() {
        assertFalse(ErrorReports.allowed("", switchOn = true))
        assertFalse(ErrorReports.allowed("  ", switchOn = true))
        assertFalse(ErrorReports.allowed(dsn, switchOn = false))
        assertTrue(ErrorReports.allowed(dsn, switchOn = true))
        ErrorReports.start(app, "", ::keepReports)
        assertFalse("no DSN, no reports", Sentry.isEnabled())
        Sentry.captureException(IllegalStateException("not sent"))
        assertEquals(emptyList<String>(), sent)

        switch(false)
        ErrorReports.start(app, dsn, ::keepReports)
        assertFalse("switched off, no reports", Sentry.isEnabled())
        Sentry.captureException(IllegalStateException("not sent"))
        assertEquals(emptyList<String>(), sent)
    }

    @Test
    fun theSwitchIsKeptForTheNextStart() {
        switch(false)
        ErrorReports.load(app)
        assertFalse(ErrorReports.on)
        switch(true)
        ErrorReports.load(app)
        assertTrue(ErrorReports.on)
    }

    @Test
    fun aReportOfRealLookingDataLeavesWithNothingPersonal() {
        ErrorReports.start(app, dsn, ::keepReports)
        assertTrue(Sentry.isEnabled())
        Sentry.setUser(User().apply { email = "scope.user@example.com" })
        Sentry.setTag("caller", "Sana Malik")
        Sentry.setExtra("transcript", "extra transcript words")
        Sentry.addBreadcrumb(Breadcrumb("breadcrumb with Bilal Traders"))

        val failure = IllegalStateException(
            "Unexpected text in transcript 'Ali Khan: send 40 cartons of basmati' from ali.khan@example.com, +92 300 1234567, 39.45.12.7"
        )
        val event = SentryEvent(failure).apply {
            message = Message().apply { formatted = "Ali Khan said the invoice is due" }
            request = Request().apply {
                url = "https://echoledger.app/api/v1/sessions?token=query-secret"
                data = "transcript body words"
                cookies = "session=cookie-secret"
                headers = mapOf("Authorization" to "Bearer header-secret")
            }
            serverName = "Hassams-S25"
            user = User().apply {
                email = "ali.khan@example.com"
                id = "user-id-123"
                ipAddress = "39.45.12.7"
                username = "alikhan"
            }
            contexts.setDevice(
                Device().apply {
                    name = "Hassam's Galaxy S25"
                    id = "device-id-456"
                    manufacturer = "samsung"
                    model = "SM-S931B"
                    timezone = TimeZone.getTimeZone("Asia/Karachi")
                    locale = "ur_PK"
                    connectionType = "wifi"
                }
            )
            contexts.setOperatingSystem(
                OperatingSystem().apply {
                    name = "Android"
                    version = "16"
                    kernelVersion = "kernel-of-hassams-phone"
                    rawDescription = "raw-of-hassams-phone"
                }
            )
            contexts["caller"] = mapOf("phone" to "+923001234567")
        }
        val hint = Hint().apply {
            addAttachment(Attachment("attached transcript".toByteArray(), "notes.txt"))
            setScreenshot(Attachment("png bytes".toByteArray(), "screenshot.png"))
        }
        Sentry.captureEvent(event, hint)

        assertEquals("one item, the event: no attachments", 1, sent.size)
        val report = sent.single()
        val secrets = listOf(
            "Ali Khan", "ali.khan", "basmati", "1234567", "39.45.12.7", "invoice", "query-secret", "transcript body", "cookie-secret",
            "header-secret", "Hassams-S25", "Hassam's", "Sana Malik", "extra transcript", "scope.user", "user-id-123", "alikhan",
            "device-id-456", "Asia/Karachi", "ur_PK", "kernel-of", "raw-of", "+923001234567", "Bilal", "breadcrumb", "notes.txt",
            "screenshot", "attached transcript", "\"user\""
        )
        secrets.forEach { assertFalse("$it was sent: $report", report.contains(it)) }
        // What helps fix it stays: the kind of error, where in the code, the phone's model and Android version.
        assertTrue(report, report.contains("IllegalStateException"))
        assertTrue(report, report.contains("aReportOfRealLookingDataLeavesWithNothingPersonal"))
        assertTrue(report, report.contains("SM-S931B"))
        assertTrue(report, report.contains("\"version\":\"16\""))
    }

    @Test
    fun turnedOffNothingMoreIsSent() {
        ErrorReports.start(app, dsn, ::keepReports)
        Sentry.captureException(IllegalStateException("one"))
        assertEquals(1, sent.size)
        switch(false)
        assertFalse(Sentry.isEnabled())
        Sentry.captureException(IllegalStateException("two"))
        assertEquals("nothing after the switch went off", 1, sent.size)
        // A report made just before the switch went off, on its way: dropped as it is about to go.
        val options = SentryAndroidOptions()
        ErrorReports.configure(options, dsn)
        assertNull(options.beforeSend!!.execute(SentryEvent(IllegalStateException("three")), Hint()))
        switch(true)
        assertNotNull(options.beforeSend!!.execute(SentryEvent(IllegalStateException("four")), Hint()))
    }

    @Test
    @Suppress("DEPRECATION") // isSendDefaultPii, kept false beside DataCollection
    fun theSettingsAskForNothingElse() {
        val options = SentryAndroidOptions()
        ErrorReports.configure(options, dsn)
        assertFalse(options.isSendDefaultPii)
        assertEquals(false, options.dataCollection.userInfo)
        assertEquals(false, options.dataCollection.filePaths)
        assertEquals(0, options.maxBreadcrumbs)
        assertFalse(options.isEnableAutoSessionTracking)
        assertNull(options.tracesSampleRate)
        assertFalse(options.isAttachScreenshot)
        assertFalse(options.isAttachViewHierarchy)
        assertFalse(options.isAttachAnrThreadDump)
        assertFalse(options.isEnableNdk)
        assertFalse(options.isTombstoneEnabled)
        assertFalse(options.isEnableRootCheck)
        assertFalse(options.logs.isEnabled)
        assertNull("no breadcrumb is kept", options.beforeBreadcrumb!!.execute(Breadcrumb("anything"), Hint()))
    }

    @Test
    fun textThatStaysLosesEmailsNumbersAddressesAndLinks() {
        assertEquals(
            "OkHttp https://echoledger.app/… for [email]",
            ErrorScrub.text("OkHttp https://echoledger.app/api/v1/sessions?token=abc123 for ali.khan@example.com")
        )
        assertEquals("wss://relay.example/…", ErrorScrub.text("wss://user:pass@relay.example/v1/assist?k=secret"))
        assertEquals("call [number] or [number]", ErrorScrub.text("call +92 300 1234567 or 0300-1234567"))
        assertEquals("office [number]", ErrorScrub.text("office (042) 3576-1234"))
        assertEquals("from [ip] and [ip] and [ip]", ErrorScrub.text("from 39.45.12.7 and 2001:db8::1 and fe80::1ff:fe23:4567:890a"))
        // What isn't personal stays.
        assertEquals("pool-2-thread-1 at 12:30:45 v8.69.1", ErrorScrub.text("pool-2-thread-1 at 12:30:45 v8.69.1"))
    }
}
