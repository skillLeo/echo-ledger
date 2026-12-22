package com.echoledger.mobile.screenshot

import android.app.Activity
import android.app.Notification
import android.content.Intent
import android.graphics.Bitmap
import android.net.Uri
import android.provider.MediaStore
import com.echoledger.mobile.assist.ScreenLooks
import com.echoledger.mobile.calls.Decisions
import com.echoledger.mobile.notify.NoticeWords
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.recording.RecordingShots
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import java.io.ByteArrayOutputStream
import java.io.IOException
import java.io.OutputStream
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.GraphicsMode
import org.robolectric.shadows.ShadowContentResolver

/**
 * The service that takes the picture Android's dialog allowed. Android's screen capture cannot run here, so the picture
 * comes from a stand-in ([ScreenshotService.grab]); saving, the note for the recording and the answer are the real ones.
 * Native graphics, so the PNG is really encoded (the legacy ones write nothing).
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class ScreenshotServiceTest : AppTest() {
    /**
     * Robolectric answers media URIs with its own media store, which numbers entries itself; here the media store is the
     * bare stand-in, so a test picks the entry's number and can watch its picture being written, or make that fail.
     */
    @Before
    fun standInMediaStore() {
        ShadowContentResolver.registerProviderInternal(MediaStore.AUTHORITY, null)
    }

    @After
    fun realScreen() {
        ScreenshotService.grab = ProjectionGrab
    }

    private val request = Screenshots.Request("rec-call-1", offsetMs = 40_000, askedAtMs = System.currentTimeMillis())

    /** The recording service is running (it hears the answer); its starts are read from the app. */
    private fun recordingServiceRunning() {
        buildService(RecordingService::class.java, Intent(app, RecordingService::class.java)).create()
        assertTrue(RecordingService.running)
    }

    private fun take(request: Screenshots.Request = this.request): ScreenshotService {
        val controller = buildService(
            ScreenshotService::class.java,
            ScreenshotService.intent(app, Activity.RESULT_OK, Intent("consent"), request)
        ).create()
        controller.startCommand(0, 1)
        pumpUntil("the service to stop") { shadowOf(controller.get()).isStoppedBySelf }
        return controller.get()
    }

    /** The media store's next entry is number [id] (Robolectric hands out the number after the one it is given). */
    private fun nextEntry(id: Int) = shadowOf(app.contentResolver).setNextDatabaseIdForInserts(id - 1)

    private fun answer(): Intent {
        val told = shadowOf(app).nextStartedService
        assertEquals(RecordingService.ACTION_SCREENSHOT, told.action)
        assertEquals(request.recordingId, told.getStringExtra(RecordingService.EXTRA_SHOT_RECORDING))
        return told
    }

    @Test
    fun `the picture is saved like the phone's screenshots, noted for its recording, and the recording service is told`() {
        recordingServiceRunning()
        ScreenshotService.grab = ScreenGrab { _, code, _ ->
            Bitmap.createBitmap(6, 4, Bitmap.Config.ARGB_8888).takeIf { code == Activity.RESULT_OK }
        }
        val resolver = shadowOf(app.contentResolver)
        nextEntry(7)
        val png = ByteArrayOutputStream()
        resolver.registerOutputStream(Uri.parse("content://media/external_primary/images/media/7"), png)

        val service = take()

        val insert = resolver.insertStatements.single().contentValues
        assertEquals("Pictures/Screenshots", insert.getAsString(MediaStore.Images.Media.RELATIVE_PATH))
        assertEquals("image/png", insert.getAsString(MediaStore.Images.Media.MIME_TYPE))
        assertTrue(
            insert.getAsString(MediaStore.Images.Media.DISPLAY_NAME),
            insert.getAsString(MediaStore.Images.Media.DISPLAY_NAME).matches(Regex("Screenshot_\\d{8}-\\d{6}_EchoLedger\\.png"))
        )
        assertEquals("hidden from the gallery until it is whole", 1, insert.getAsInteger(MediaStore.Images.Media.IS_PENDING))
        assertEquals(0, resolver.updateStatements.single().contentValues.getAsInteger(MediaStore.Images.Media.IS_PENDING))
        assertTrue("the PNG was written", png.size() > 0)
        val shot = RecordingShots.forRecording(request.recordingId).single()
        assertEquals(Uri.parse("content://media/external_primary/images/media/7"), shot.uri)
        assertTrue("where it sits in the call: ${shot.offsetMs}", shot.offsetMs in 40_000L..60_000L)
        assertEquals(Screenshots.Outcome.SAVED.wire, answer().getStringExtra(RecordingService.EXTRA_SHOT_OUTCOME))
        assertTrue("it was a foreground service, and its notification is gone", shadowOf(service).notificationShouldRemoved)
    }

    @Test
    fun `the manifest declares the screenshot service as mediaProjection and its activity out of Recents`() {
        val manifest = java.io.File("src/main/AndroidManifest.xml").readText()
        val service = Regex("""<service\s+android:name="\.screenshot\.ScreenshotService"[^>]*>""").find(manifest)?.value.orEmpty()
        assertTrue(service, service.contains("""android:foregroundServiceType="mediaProjection""""))
        assertTrue(service, service.contains("""android:exported="false""""))
        val activity = Regex("""<activity\s+android:name="\.screenshot\.ScreenshotActivity"[^>]*>""").find(manifest)?.value.orEmpty()
        assertTrue(activity, activity.contains("""android:excludeFromRecents="true""""))
        assertTrue(activity, activity.contains("Theme.EchoLedger.Translucent"))
        assertTrue(manifest.contains("android.permission.FOREGROUND_SERVICE_MEDIA_PROJECTION"))
    }

    @Test
    fun `no picture from the screen is a failure, said to the recording service, and nothing is saved or noted`() {
        recordingServiceRunning()
        ScreenshotService.grab = ScreenGrab { _, _, _ -> null }

        take()

        assertTrue(shadowOf(app.contentResolver).insertStatements.isEmpty())
        assertTrue(RecordingShots.forRecording(request.recordingId).isEmpty())
        assertEquals(Screenshots.Outcome.FAILED.wire, answer().getStringExtra(RecordingService.EXTRA_SHOT_OUTCOME))
    }

    @Test
    fun `a picture that cannot be written is removed again and is a failure`() {
        recordingServiceRunning()
        ScreenshotService.grab = ScreenGrab { _, _, _ -> Bitmap.createBitmap(2, 2, Bitmap.Config.ARGB_8888) }

        // The media store takes the entry but the picture can't be written (storage full).
        val resolver = shadowOf(app.contentResolver)
        nextEntry(8)
        resolver.registerOutputStream(
            Uri.parse("content://media/external_primary/images/media/8"),
            object : OutputStream() {
                override fun write(b: Int): Unit = throw IOException("no space left")
            }
        )
        take()

        assertEquals(1, resolver.insertStatements.size)
        assertEquals("the half-made entry is deleted", 1, resolver.deleteStatements.size)
        assertTrue(RecordingShots.forRecording(request.recordingId).isEmpty())
        assertEquals(Screenshots.Outcome.FAILED.wire, answer().getStringExtra(RecordingService.EXTRA_SHOT_OUTCOME))
    }

    /** A picture of the screen, written to the media store's entry [id] (which takes it). */
    private fun aPicture(id: Int) {
        ScreenshotService.grab = ScreenGrab { _, _, _ -> Bitmap.createBitmap(4, 4, Bitmap.Config.ARGB_8888) }
        nextEntry(id)
        val entry = Uri.parse("content://media/external_primary/images/media/$id")
        shadowOf(app.contentResolver).registerOutputStream(entry, ByteArrayOutputStream())
    }

    /**
     * A recording being deleted keeps no picture: one whose Stop and delete is counting down (stored, waiting out its
     * Undo), or one deleted for good while the picture was taken. The picture itself is saved in the gallery as asked.
     */
    @Test
    fun `a picture taken while its recording is being deleted is saved but not kept with the recording`() {
        recordingServiceRunning()
        app.storeRecording(id = request.recordingId, state = Decisions.DISCARDING)
        aPicture(21)

        take()

        assertEquals("the picture is in the gallery", 1, shadowOf(app.contentResolver).insertStatements.size)
        assertEquals(Screenshots.Outcome.SAVED.wire, answer().getStringExtra(RecordingService.EXTRA_SHOT_OUTCOME))
        assertTrue("not kept with a recording being deleted", RecordingShots.forRecording(request.recordingId).isEmpty())
        assertTrue(com.echoledger.mobile.recording.CaptureLog.lines(app).any { it.contains("not kept with its recording") })

        // Deleted for good while the next one was taken: the list does not come back with it.
        app.graph.recordings.delete(request.recordingId)
        aPicture(22)
        take()
        assertTrue(RecordingShots.forRecording(request.recordingId).isEmpty())
        RecordingShots.drain()
        val file = java.io.File(app.filesDir, "recording-shots.json")
        val written = file.takeIf { it.exists() }?.readText().orEmpty()
        assertTrue("nothing written for it: $written", request.recordingId !in written)
    }

    @Test
    fun `a recording kept as it was still gets its picture`() {
        recordingServiceRunning()
        app.storeRecording(id = request.recordingId, state = "pending_decision")
        aPicture(23)

        take()

        assertEquals(1, RecordingShots.forRecording(request.recordingId).size)
    }

    @Test
    fun `with no recording service running nobody is told, and nothing breaks`() {
        assertTrue(!RecordingService.running)
        ScreenshotService.grab = ScreenGrab { _, _, _ -> null }

        take()

        assertEquals(null, shadowOf(app).nextStartedService)
    }

    /**
     * Screen help's look carries its press's number from the press to the picture: a dialog accepted after its press
     * was over (left open past the 60 s timeout, then a new press) gives its picture to nobody.
     */
    @Test
    fun `a look's picture reaches only the press it was asked for`() {
        val asked = mutableListOf<Int>()
        val looks = ScreenLooks(capture = { _, number -> asked.add(number) })
        ScreenLooks.replace(looks)
        try {
            looks.follow(com.echoledger.mobile.ui.v2.assist.FixtureAssistAdapter(meetingType = null, stepMs = 0))
            looks.setOn(true)
            looks.look("What is this error?")
            val number = asked.single()
            val light = IntArray(270 * 600) { android.graphics.Color.rgb(240, 240, 236) }
            ScreenshotService.grab = ScreenGrab { _, _, _ -> Bitmap.createBitmap(light, 270, 600, Bitmap.Config.ARGB_8888) }
            val back = Screenshots.Request.from(request.copy(look = true, press = number).into(Intent()))
            assertEquals(Screenshots.Request(request.recordingId, request.offsetMs, request.askedAtMs, true, number), back)

            take(request.copy(look = true, press = number + 1))
            assertTrue("the press still waits for its own picture", looks.state.value.capturing)
            assertNull(looks.state.value.ask)

            take(request.copy(look = true, press = number))
            assertFalse(looks.state.value.capturing)
            assertEquals("its own picture: asked about before it goes", ScreenLooks.Ask.Unread, looks.state.value.ask)
            assertTrue("a look is never saved", shadowOf(app.contentResolver).insertStatements.isEmpty())
        } finally {
            ScreenLooks.replace(null)
        }
    }

    /** Screen help's look (V23-28) is no screenshot: its notification says what happens, in the app's language. */
    @Test
    fun `while screen help looks, its notification says so, in English and Urdu`() {
        assertEquals("Looking at your screen", titleWhileTaking(request.copy(look = true)))
        assertEquals("the pill's screenshot keeps its words", "Taking a screenshot", titleWhileTaking(request))
        val en = com.echoledger.mobile.notify.AppWords.resources(app, "en")
        val ur = com.echoledger.mobile.notify.AppWords.resources(app, "ur")
        assertEquals(
            NoticeWords.RLM + "آپ کی اسکرین دیکھی جا رہی ہے",
            NoticeWords.say(ur, en, "Looking at your screen")
        )
    }

    /** The foreground notification's title while [request]'s picture is being taken (it goes once the picture is). */
    private fun titleWhileTaking(request: Screenshots.Request): String? {
        val release = java.util.concurrent.CountDownLatch(1)
        ScreenshotService.grab = ScreenGrab { _, _, _ ->
            release.await(5, java.util.concurrent.TimeUnit.SECONDS)
            null
        }
        val controller = buildService(
            ScreenshotService::class.java,
            ScreenshotService.intent(app, Activity.RESULT_OK, Intent("consent"), request)
        ).create()
        controller.startCommand(0, 1)
        val title = shadowOf(controller.get()).lastForegroundNotification?.extras?.getString(Notification.EXTRA_TITLE)
        release.countDown()
        pumpUntil("the service to stop") { shadowOf(controller.get()).isStoppedBySelf }
        return title
    }

    /**
     * Keep on screen help's last look: a JPEG in Pictures/Screenshots noted with its recording; when that recording is
     * deleted for good between the check and the note, the picture is taken out of the gallery again.
     */
    @Test
    fun `a kept look is saved with its recording, and taken out again when the recording went meanwhile`() {
        val jpeg = byteArrayOf(-1, -40, -1, -32, 1, 2, 3)
        val look = ScreenLooks.Kept(jpeg, System.currentTimeMillis(), 12_000)
        val resolver = shadowOf(app.contentResolver)
        nextEntry(31)
        val written = ByteArrayOutputStream()
        resolver.registerOutputStream(Uri.parse("content://media/external_primary/images/media/31"), written)
        assertTrue(Screenshots.keepLook(app, look, "rec-look-1"))
        assertEquals("image/jpeg", resolver.insertStatements.single().contentValues.getAsString(MediaStore.Images.Media.MIME_TYPE))
        assertTrue(written.toByteArray().contentEquals(jpeg))
        assertEquals(12_000L, RecordingShots.forRecording("rec-look-1").single().offsetMs)
        assertTrue(resolver.deleteStatements.isEmpty())

        RecordingShots.forget(app, "rec-look-gone")
        nextEntry(32)
        resolver.registerOutputStream(Uri.parse("content://media/external_primary/images/media/32"), ByteArrayOutputStream())
        assertFalse(Screenshots.keepLook(app, look, "rec-look-gone"))
        assertEquals(2, resolver.insertStatements.size)
        assertEquals(
            "nothing left in the gallery",
            Uri.parse("content://media/external_primary/images/media/32"),
            resolver.deleteStatements.single().uri
        )
        assertTrue(RecordingShots.forRecording("rec-look-gone").isEmpty())
    }
}
