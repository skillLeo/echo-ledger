package com.echoledger.mobile.core

import android.view.WindowManager.LayoutParams.FLAG_SECURE
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger
import kotlin.concurrent.thread
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * Each live-words window's Private or Visible state (the owner's decisions, 2.0.5, 2.1's MOM-02 and 2026-12-19's
 * docs/PLAN_CALL_ASSISTANT.md D2 and CA-A4: Private in every call, one switch per window, a choice lasting until the window
 * closes or the call ends) and the state of the floating windows (pure; see PrivateWindowsTest for the windows
 * themselves). The state tests run with Android 15's rules unless they say otherwise.
 */
class ShareGuardTest {
    @Before fun reset() = ShareGuard.resetForTest(platform = 35)

    @After fun clean() = ShareGuard.resetForTest()

    private val captions = LiveWindow.CAPTIONS
    private val assist = LiveWindow.ASSIST
    private val translate = LiveWindow.TRANSLATE

    @Test
    fun `only the live-words windows are ever secure, and only while hidden`() {
        listOf(true, false).forEach { detects ->
            assertFalse(ShareGuard.secureWindow(liveWords = true, hideLive = false, shared = true, detects = detects))
            assertFalse(ShareGuard.secureWindow(liveWords = true, hideLive = false, shared = false, detects = detects))
            // The pill and the after-call card always show.
            listOf(true, false).forEach { shared ->
                assertFalse(ShareGuard.secureWindow(liveWords = false, hideLive = true, shared = shared, detects = detects))
                assertFalse(ShareGuard.secureWindow(liveWords = false, hideLive = false, shared = shared, detects = detects))
            }
        }
    }

    @Test
    fun `a Private window is secure in a share, and on Android 14 and older whenever it is open`() {
        assertTrue("in a share Android reports", ShareGuard.secureWindow(liveWords = true, hideLive = true, shared = true, detects = true))
        assertTrue(
            "before Android 15, without any signal",
            ShareGuard.secureWindow(liveWords = true, hideLive = true, shared = false, detects = false)
        )
        assertTrue(ShareGuard.secureWindow(liveWords = true, hideLive = true, shared = true, detects = false))
    }

    @Test
    fun `from Android 15 a live-words window is secure only while Android reports a share, so screenshots work`() {
        assertTrue(ShareGuard.detectsShares(35))
        assertTrue(ShareGuard.detectsShares(37))
        assertFalse("no share", ShareGuard.secureWindow(liveWords = true, hideLive = true, shared = false, detects = true))
        assertFalse("no note there", ShareGuard.blocksScreenshots(hideLive = true, detects = true))
    }

    @Test
    fun `on Android 14 and older nothing reports a share, so the choice alone decides, and Private blocks screenshots`() {
        listOf(29, 33, 34).forEach { sdk -> assertFalse("$sdk", ShareGuard.detectsShares(sdk)) }
        assertTrue(ShareGuard.secureWindow(liveWords = true, hideLive = true, shared = false, detects = false))
        assertTrue("the captions' note", ShareGuard.blocksScreenshots(hideLive = true, detects = false))
        assertFalse(ShareGuard.blocksScreenshots(hideLive = false, detects = false))
    }

    // ---- One switch per window, Private in every call (CA-A4) ------------------------------------------------------

    @Test
    fun `every window starts Private, on every Android version`() {
        listOf(29, 34, 35, 37).forEach { sdk ->
            ShareGuard.resetForTest(platform = sdk)
            assertEquals("$sdk", LiveWindow.ALL, ShareGuard.captureHidden.value)
        }
    }

    @Test
    fun `the header switch turns its own window Private or Visible, and closing ends the choice`() {
        ShareGuard.toggleCapture(captions)
        assertEquals("Visible", LiveWindow.ALL - captions, ShareGuard.captureHidden.value)
        ShareGuard.toggleCapture(captions)
        assertEquals("Private again", LiveWindow.ALL, ShareGuard.captureHidden.value)
        ShareGuard.toggleCapture(translate)
        ShareGuard.toggleCapture(assist)
        ShareGuard.closed(translate)
        assertEquals("closed: Private next time, the other choice stays", LiveWindow.ALL - assist, ShareGuard.captureHidden.value)
        ShareGuard.closed(captions)
        assertEquals("closing a Private window changes nothing", LiveWindow.ALL - assist, ShareGuard.captureHidden.value)
    }

    @Test
    fun `each window has its own choice, and changing one leaves the others as they are`() {
        assertEquals("Private by default", LiveWindow.ALL, ShareGuard.captureHidden.value)
        ShareGuard.setCaptureHidden(captions, false)
        assertFalse(ShareGuard.hides(captions))
        assertTrue(ShareGuard.hides(assist))
        assertTrue(ShareGuard.hides(translate))
        ShareGuard.setCaptureHidden(translate, false)
        assertEquals(setOf(LiveWindow.PILL, assist), ShareGuard.captureHidden.value)
        ShareGuard.setCaptureHidden(captions, true)
        assertEquals(setOf(LiveWindow.PILL, captions, assist), ShareGuard.captureHidden.value)
    }

    @Test
    fun `in a share only the hidden windows carry the flag, and only until it ends`() {
        ShareGuard.setCaptureHidden(assist, false)
        ShareGuard.setCaptureHidden(LiveWindow.PILL, false)
        ShareGuard.setShared(true)
        assertEquals(setOf(captions, translate), ShareGuard.liveSecure.value)
        assertTrue(ShareGuard.secure(captions))
        assertFalse("shown in shares: plain", ShareGuard.secure(assist))
        ShareGuard.setCaptureHidden(captions, false)
        assertEquals("shown again: its flag goes at once", setOf(translate), ShareGuard.liveSecure.value)
        ShareGuard.setCaptureHidden(assist, true)
        assertEquals("hidden during the share: its flag comes at once", setOf(assist, translate), ShareGuard.liveSecure.value)
        ShareGuard.setShared(false)
        assertEquals("the share ended", emptySet<LiveWindow>(), ShareGuard.liveSecure.value)
    }

    /** The owner's decision (2026-12-19): hidden from capture must still be visible to the person. */
    @Test
    fun `hidden from screen shares still shows its words on the person's screen, in a share too`() {
        val seen = mutableListOf<Boolean>()
        val stop = ShareGuard.observe { seen += it }
        ShareGuard.setShared(true)
        assertTrue("a black box in the share, readable on the phone", ShareGuard.textVisible.value)
        assertEquals(LiveWindow.ALL, ShareGuard.liveSecure.value)
        ShareGuard.setShared(false)
        stop()
        assertEquals("never turned off by a share", listOf(true), seen)
    }

    @Test
    fun `from Android 15 the flag follows the share, and its listeners hear each change once`() {
        val seen = mutableListOf<Set<LiveWindow>>()
        val stop = ShareGuard.observeLiveSecure { seen += it }
        ShareGuard.setShared(true)
        assertEquals(LiveWindow.ALL, ShareGuard.liveSecure.value)
        ShareGuard.setShared(true)
        ShareGuard.setHidden(true)
        LiveWindow.entries.forEach { ShareGuard.setCaptureHidden(it, false) }
        assertEquals("Visible: plain in the share", emptySet<LiveWindow>(), ShareGuard.liveSecure.value)
        LiveWindow.entries.forEach { ShareGuard.closed(it) }
        ShareGuard.setShared(false)
        assertEquals("the share ended", emptySet<LiveWindow>(), ShareGuard.liveSecure.value)
        stop()
        ShareGuard.setShared(true)
        // Each made Visible in turn, then each closed in turn, then the share ends.
        val made = LiveWindow.entries.runningFold(LiveWindow.ALL) { acc, w -> acc - w }.drop(1)
        val closed = LiveWindow.entries.runningFold(emptySet<LiveWindow>()) { acc, w -> acc + w }.drop(1)
        assertEquals(listOf(emptySet<LiveWindow>(), LiveWindow.ALL) + made + closed + listOf(emptySet()), seen)
    }

    @Test
    fun `on Android 14 the flag follows each window's choice alone, without any share`() {
        ShareGuard.resetForTest(platform = 34)
        assertEquals("Private from the start", LiveWindow.ALL, ShareGuard.liveSecure.value)
        ShareGuard.setCaptureHidden(LiveWindow.PILL, false)
        ShareGuard.setCaptureHidden(assist, false)
        ShareGuard.setCaptureHidden(translate, false)
        assertEquals(setOf(captions), ShareGuard.liveSecure.value)
        ShareGuard.setShared(true)
        ShareGuard.setShared(false)
        assertEquals(setOf(captions), ShareGuard.liveSecure.value)
        ShareGuard.setCaptureHidden(captions, false)
        assertEquals(emptySet<LiveWindow>(), ShareGuard.liveSecure.value)
    }

    @Test
    fun `the secure flag leaves every other flag alone`() {
        val others = listOf(0, 0x0008, 0x0010 or 0x0100, 0x0008 or 0x0020 or 0x0100 or 0x40000, 0x7FFFFFFF and FLAG_SECURE.inv())
        others.forEach { flags ->
            assertEquals(flags or FLAG_SECURE, ShareGuard.windowFlags(flags, secure = true))
            assertEquals(flags, ShareGuard.windowFlags(flags, secure = false))
            assertEquals("set twice is set once", flags or FLAG_SECURE, ShareGuard.windowFlags(flags or FLAG_SECURE, secure = true))
            assertEquals("off clears a flag set before", flags, ShareGuard.windowFlags(flags or FLAG_SECURE, secure = false))
        }
    }

    @Test
    fun `hidden by the person wins either way`() {
        listOf(true, false).forEach { private ->
            LiveWindow.entries.forEach { ShareGuard.setCaptureHidden(it, private) }
            ShareGuard.setHidden(true)
            assertFalse(ShareGuard.textVisible.value)
            ShareGuard.setShared(true)
            assertFalse(ShareGuard.textVisible.value)
            ShareGuard.setHidden(false)
            ShareGuard.setShared(false)
        }
    }

    @Test
    fun `a window that opens first is never readable in a screen share, yet not secure before one`() {
        assertEquals(LiveWindow.ALL, ShareGuard.captureHidden.value)
        assertEquals(emptySet<LiveWindow>(), ShareGuard.liveSecure.value)
    }

    @Test
    fun `listeners of the choices hear the current ones, then each change once`() {
        val seen = mutableListOf<Set<LiveWindow>>()
        val stop = ShareGuard.observeCaptureHidden { seen += it }
        ShareGuard.setCaptureHidden(captions, false)
        ShareGuard.setCaptureHidden(captions, false)
        ShareGuard.setHidden(true)
        ShareGuard.setShared(true)
        ShareGuard.setCaptureHidden(captions, true)
        stop()
        ShareGuard.setCaptureHidden(assist, false)
        assertEquals(listOf(LiveWindow.ALL, LiveWindow.ALL - captions, LiveWindow.ALL), seen)
    }

    @Test
    fun `the tile and the hide button toggle the person's choice`() {
        assertTrue(ShareGuard.toggleHidden())
        assertTrue(ShareGuard.hiddenByUser.value)
        assertFalse(ShareGuard.textVisible.value)
        assertFalse(ShareGuard.toggleHidden())
        assertTrue(ShareGuard.textVisible.value)
    }

    /**
     * The choices arrive from one thread while taps toggle on another. Before v1.8.1's follow-up a toggle read and wrote
     * in two steps, so taps could get lost and the windows could stay a dot after the last one.
     */
    @Test
    fun `taps and choice changes from several threads never lose a tap or leave a stale dot`() {
        val start = CountDownLatch(1)
        val hides = AtomicInteger()
        val shows = AtomicInteger()
        val togglers = (1..4).map {
            thread {
                start.await(10, TimeUnit.SECONDS)
                repeat(TOGGLES) { if (ShareGuard.toggleHidden()) hides.incrementAndGet() else shows.incrementAndGet() }
            }
        }
        val setting = thread {
            start.await(10, TimeUnit.SECONDS)
            repeat(TOGGLES) { i ->
                ShareGuard.setCaptureHidden(LiveWindow.entries[i % 3], i % 2 != 0)
                ShareGuard.setShared(i % 3 == 0)
            }
            LiveWindow.entries.forEach { ShareGuard.closed(it) }
            ShareGuard.setShared(false)
        }
        start.countDown()
        (togglers + setting).forEach { it.join(TimeUnit.SECONDS.toMillis(30)) }
        assertTrue("every thread finished", (togglers + setting).none { it.isAlive })

        assertEquals("every tap counted once: as many hides as shows", hides.get(), shows.get())
        assertFalse("an even number of taps leaves the windows shown", ShareGuard.hiddenByUser.value)
        assertEquals("what the windows show matches the state", !ShareGuard.hiddenByUser.value, ShareGuard.textVisible.value)
        assertTrue(ShareGuard.textVisible.value)
        assertEquals(LiveWindow.ALL, ShareGuard.captureHidden.value)
    }

    /** Review of v1.8.1: Hide never outlives the process, and a new process starts every window Private. */
    @Test
    fun `a new process starts every window Private and shown to the person`() {
        ShareGuard.setCaptureHidden(captions, false)
        ShareGuard.setHidden(true)
        ShareGuard.setShared(true)
        ShareGuard.resetForTest(platform = 35) // the process ends and a new one starts
        assertEquals(LiveWindow.ALL, ShareGuard.captureHidden.value)
        assertFalse(ShareGuard.hiddenByUser.value)
        assertFalse(ShareGuard.shared.value)
        assertTrue(ShareGuard.textVisible.value)
    }

    @Test
    fun `the retired switch's first value still reads older settings`() {
        assertTrue(ShareGuard.defaultHideLive(35))
        assertFalse(ShareGuard.defaultHideLive(34))
    }

    @Test
    fun `the account's switch off - a new call's windows start Visible, Live Translate still Private`() {
        ShareGuard.setAccountDefault(private = false, kept = true)
        assertEquals(setOf(translate), ShareGuard.captureHidden.value)
        ShareGuard.setAccountDefault(private = true, kept = true)
        assertEquals(LiveWindow.ALL, ShareGuard.captureHidden.value)
    }

    @Test
    fun `a sync in a call applies from the next call, never to a window that is open`() {
        ShareGuard.setCall(true)
        ShareGuard.opened(LiveWindow.PILL)
        ShareGuard.setAccountDefault(private = false, kept = true)
        assertTrue(ShareGuard.inCall.value)
        assertTrue("the pill is open: it stays as it started", ShareGuard.hides(LiveWindow.PILL))
        assertTrue("the call keeps the switch as it started", ShareGuard.hides(captions))
        ShareGuard.opened(captions)
        ShareGuard.gone(captions)
        ShareGuard.closed(captions)
        assertTrue("closed in the same call: still the call's default", ShareGuard.hides(captions))
        ShareGuard.setCall(false)
        assertFalse(ShareGuard.inCall.value)
        assertTrue("still open after the call: as it was until it closes", ShareGuard.hides(LiveWindow.PILL))
        assertFalse("the next call starts Visible", ShareGuard.hides(captions))
        assertFalse(ShareGuard.hides(assist))
        assertTrue(ShareGuard.hides(translate))
        ShareGuard.gone(LiveWindow.PILL)
        ShareGuard.closed(LiveWindow.PILL)
        assertFalse(ShareGuard.hides(LiveWindow.PILL))
    }

    @Test
    fun `a voice note is not a call - a sync applies at once, but not to its open pill`() {
        ShareGuard.opened(LiveWindow.PILL)
        ShareGuard.setAccountDefault(private = false, kept = true)
        assertFalse(ShareGuard.inCall.value)
        assertFalse("not open: the account's value now", ShareGuard.hides(captions))
        assertTrue("open: unchanged", ShareGuard.hides(LiveWindow.PILL))
        ShareGuard.gone(LiveWindow.PILL)
        assertFalse("closed: it takes the account's value", ShareGuard.hides(LiveWindow.PILL))
    }

    @Test
    fun `a closed window opens next time with the account's default, Live Translate always Private`() {
        ShareGuard.setAccountDefault(private = false, kept = true)
        ShareGuard.opened(assist)
        ShareGuard.toggleCapture(assist)
        assertTrue(ShareGuard.hides(assist))
        ShareGuard.gone(assist)
        ShareGuard.closed(assist)
        assertFalse("the choice ended with the window", ShareGuard.hides(assist))
        ShareGuard.toggleCapture(translate)
        ShareGuard.closed(translate)
        assertTrue(ShareGuard.hides(translate))
    }

    @Test
    fun `the reason shows only for a call window the account set, never for one the person chose`() {
        assertEquals("no account value kept: no reason", emptySet<LiveWindow>(), ShareGuard.fromAccount.value)
        ShareGuard.setAccountDefault(private = true, kept = true)
        assertEquals(setOf(LiveWindow.PILL, captions, assist), ShareGuard.fromAccount.value)
        ShareGuard.opened(captions)
        ShareGuard.toggleCapture(captions)
        ShareGuard.toggleCapture(captions)
        assertTrue(ShareGuard.hides(captions))
        assertEquals("Private again, but by the person's own choice", setOf(LiveWindow.PILL, assist), ShareGuard.fromAccount.value)
        ShareGuard.gone(captions)
        ShareGuard.closed(captions)
        assertEquals(setOf(LiveWindow.PILL, captions, assist), ShareGuard.fromAccount.value)
        ShareGuard.setAccountDefault(private = true, kept = false)
        assertEquals("the flag went off", emptySet<LiveWindow>(), ShareGuard.fromAccount.value)
    }

    @Test
    fun `a window whose flag did not hold says so until Try again holds it`() {
        val tries = AtomicInteger()
        val stop = ShareGuard.onRetry { tries.incrementAndGet() }
        ShareGuard.setFailed(captions, true)
        assertEquals(setOf(captions), ShareGuard.failed.value)
        ShareGuard.retry()
        assertEquals(1, tries.get())
        ShareGuard.setFailed(captions, false)
        assertEquals(emptySet<LiveWindow>(), ShareGuard.failed.value)
        ShareGuard.setFailed(captions, true)
        ShareGuard.closed(captions)
        assertEquals("closed: nothing left to fail", emptySet<LiveWindow>(), ShareGuard.failed.value)
        ShareGuard.setFailed(captions, true)
        ShareGuard.opened(captions)
        assertEquals("opened again: asked again", emptySet<LiveWindow>(), ShareGuard.failed.value)
        stop()
        ShareGuard.retry()
        assertEquals(1, tries.get())
    }

    private companion object {
        /** Even, so the four togglers end where they began. */
        const val TOGGLES = 20_000
    }
}
