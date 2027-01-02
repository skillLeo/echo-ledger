package com.echoledger.mobile.calls

import android.Manifest
import android.net.Uri
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.testsupport.EndsTheApp
import java.time.ZoneId
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

/**
 * MOM-03: which pictures belong to a call (those taken while it was recorded and the 2 seconds after), each moment
 * once, at its place in the recording; when a picked picture was taken; and what photo access is asked for, by which
 * Android.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class CallScreenshotsTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private val start = 1_700_000_000_000L
    private fun uri(n: Int) = Uri.parse("content://media/external/images/media/$n")

    /**
     * Only what was taken during the call and the 2 seconds after it (the screenshot taken as it ended),
     * never the banking or code screenshots of the minute after.
     */
    @Test
    fun theCallsPicturesAreThoseTakenDuringItAndTwoSecondsAfterInTimeOrder() {
        val taken = listOf(
            uri(1) to start - 1,
            uri(2) to start + 90_000,
            uri(3) to start + 10_000,
            uri(4) to start + 120_000 + 2_000,
            uri(5) to start + 120_000 + 2_001,
            uri(6) to start + 120_000 + 30_000,
            uri(3) to start + 10_000
        )
        val shots = CallScreenshots.during(start, 120_000, taken)
        assertEquals(listOf(uri(3), uri(2), uri(4)), shots.map { it.uri })
        assertEquals(listOf(10_000L, 90_000L, 122_000L), shots.map { it.offsetMs })
        assertEquals(start + 10_000, shots.first().timeMs)
        assertEquals(start..start + 122_000, CallScreenshots.window(start, 120_000))
    }

    /** A call back to back with the next: its 2 seconds after end where the next begins, whose pictures are the next's. */
    @Test
    fun aCallsWindowEndsWhereTheNextRecordingBegins() {
        val next = start + 121_000
        assertEquals(start..start + 120_999, CallScreenshots.window(start, 120_000, next))
        assertEquals("a later next changes nothing", start..start + 122_000, CallScreenshots.window(start, 120_000, start + 600_000))
        val taken = listOf(uri(1) to start + 119_000, uri(2) to start + 121_000, uri(3) to start + 121_500)
        assertEquals(listOf(uri(1)), CallScreenshots.during(start, 120_000, taken, next).map { it.uri })
    }

    @Test
    fun aScreenshotWithinASecondOfOneOfOursIsTheSameMomentAndAddedOnesGo() {
        val ours = listOf(CallShot(uri(10), start + 5_000, 5_000))
        val screenshots = listOf(
            CallShot(uri(1), start + 5_400, 5_400),
            CallShot(uri(2), start + 30_000, 30_000),
            CallShot(uri(3), start + 2_000, 2_000)
        )
        val merged = CallScreenshots.merge(ours, screenshots, added = setOf(uri(3).toString()))
        assertEquals(listOf(uri(10), uri(2)), merged.map { it.uri })
    }

    @Test
    fun aPickedPictureGoesAtItsTimeInTheCallElseAtTheStartNeverOutsideIt() {
        assertEquals(42_000L, CallScreenshots.place(start, 120_000, start + 42_000))
        assertEquals("a minute after the end still counts", 170_000L, CallScreenshots.place(start, 120_000, start + 170_000))
        assertEquals("another day: at the start", 0L, CallScreenshots.place(start, 120_000, start - 86_400_000))
        assertEquals("no time: at the start", 0L, CallScreenshots.place(start, 120_000, null))
        assertEquals("a place asked for is kept within the call", 180_000L, CallScreenshots.place(start, 120_000, null, elseMs = 999_999))
    }

    @Test
    fun aRecordingsStartReadsAsThePhoneAndTheServerWriteIt() {
        assertEquals(1_792_832_400_000L, CallScreenshots.epochMs("2026-10-24T09:00:00Z"))
        assertEquals(1_792_832_400_000L, CallScreenshots.epochMs("2026-10-24T09:00:00+00:00"))
        assertEquals(1_792_814_400_000L, CallScreenshots.epochMs("2026-10-24T09:00:00+05:00"))
        assertNull(CallScreenshots.epochMs("yesterday"))
        assertNull(CallScreenshots.epochMs(null))
    }

    @Test
    fun aPicturesOwnRecordOfWhenItWasTakenIsReadWithItsZone() {
        val karachi = ZoneId.of("Asia/Karachi")
        assertEquals(1_765_445_525_000L, SystemScreenshots.exifTime("2025:12:11 14:32:05", "+05:00", karachi))
        val phoneZone = SystemScreenshots.exifTime("2025:12:11 14:32:05", null, karachi)
        assertEquals("without its offset, the phone's zone", 1_765_445_525_000L, phoneZone)
        assertEquals(1_765_463_525_000L, SystemScreenshots.exifTime("2025:12:11 14:32:05", "+00:00", karachi))
        assertNull(SystemScreenshots.exifTime("not a time", null, karachi))
        assertNull(SystemScreenshots.exifTime(null, null, karachi))
    }

    @Test
    fun photoAccessIsThePhotosFromAndroid13AndAnyPickedOnesFrom14() {
        assertEquals(listOf(Manifest.permission.READ_EXTERNAL_STORAGE), SystemScreenshots.permissions(32).toList())
        assertEquals(listOf(Manifest.permission.READ_MEDIA_IMAGES), SystemScreenshots.permissions(33).toList())
        assertEquals(
            listOf(Manifest.permission.READ_MEDIA_IMAGES, Manifest.permission.READ_MEDIA_VISUAL_USER_SELECTED),
            SystemScreenshots.permissions(34).toList()
        )
        val app = ApplicationProvider.getApplicationContext<android.app.Application>()
        assertEquals(SystemScreenshots.Access.NONE, SystemScreenshots.access(app))
        shadowOf(app).grantPermissions(Manifest.permission.READ_MEDIA_VISUAL_USER_SELECTED)
        assertEquals("the person picked some photos", SystemScreenshots.Access.PARTIAL, SystemScreenshots.access(app))
        shadowOf(app).grantPermissions(Manifest.permission.READ_MEDIA_IMAGES)
        assertEquals(SystemScreenshots.Access.FULL, SystemScreenshots.access(app))
        assertTrue("this build may ask for it", SystemScreenshots.canAsk(app))
    }

    @Test
    fun withoutPhotoAccessOnlyTheRecordingsOwnPicturesCount() {
        val app = ApplicationProvider.getApplicationContext<android.app.Application>()
        val saved = CallPictures.ours to CallPictures.screenshots
        try {
            CallPictures.ours = CallShots { id -> if (id == "rec-1") listOf(CallShot(uri(10), start + 5_000, 5_000)) else emptyList() }
            CallPictures.screenshots = { _, _ -> listOf(uri(1) to start + 60_000) }
            assertEquals(listOf(uri(10)), CallPictures.of(app, "rec-1", start, 120_000).map { it.uri })
            shadowOf(app).grantPermissions(Manifest.permission.READ_MEDIA_IMAGES)
            assertEquals(listOf(uri(10), uri(1)), CallPictures.of(app, "rec-1", start, 120_000).map { it.uri })
            val elsewhere = CallPictures.of(app, null, start, 120_000).map { it.uri }
            assertEquals("recorded elsewhere: the phone's screenshots only", listOf(uri(1)), elsewhere)
        } finally {
            CallPictures.ours = saved.first
            CallPictures.screenshots = saved.second
        }
    }
}
