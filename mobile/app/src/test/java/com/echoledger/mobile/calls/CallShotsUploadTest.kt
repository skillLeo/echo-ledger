package com.echoledger.mobile.calls

import android.graphics.Bitmap
import android.graphics.Color
import android.net.Uri
import androidx.work.ListenableWorker
import androidx.work.WorkInfo
import androidx.work.WorkManager
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.util.AppClock
import java.io.ByteArrayOutputStream
import java.io.File
import java.security.MessageDigest
import java.time.Duration
import java.time.Instant
import java.time.ZoneOffset
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.runBlocking
import mockwebserver3.RecordedRequest
import org.junit.After
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.GraphicsMode

/**
 * MOM-03: a call's pictures go to its recording as screen moments (`POST /api/sessions/{id}/screens`), at their places in
 * it, as pictures added by hand: a picture within the server's limits as it is, a bigger one as a JPEG small enough;
 * one sent is not offered again; a plan without screen moments stops at the first. From the after-call notification
 * they go in the background once the recording is on the server.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class CallShotsUploadTest : AppTest() {
    private val session = "01JSESSIONSHOTS00000000000"
    private val start = 1_700_000_000_000L

    @Before
    fun serve() {
        runBlocking { app.pairLocally(server) }
        var n = 0
        server.on("POST", "/api/sessions/$session/screens") {
            n++
            val at = field(it, "at_ms")
            FakeServer.json(201, """{"data":{"id":"01JSCREEN$n","index":$n,"at_ms":$at,"width":2,"height":2,"trigger":"manual"}}""")
        }
    }

    @After
    fun reset() {
        CallPictures.ours = CallShots { emptyList() }
        AppClock.reset()
    }

    private fun field(request: RecordedRequest, name: String): String = Regex("name=\"$name\"\\r\\n(?:[^\\r\\n]+\\r\\n)*\\r\\n([^\\r\\n]*)")
        .find(request.body!!.string(Charsets.ISO_8859_1))!!.groupValues[1]

    private fun png(width: Int = 40, height: Int = 20): ByteArray {
        val picture = Bitmap.createBitmap(width, height, Bitmap.Config.ARGB_8888).apply { eraseColor(Color.rgb(20, 120, 200)) }
        return ByteArrayOutputStream().also { picture.compress(Bitmap.CompressFormat.PNG, 100, it) }.toByteArray()
    }

    private fun file(name: String, bytes: ByteArray): Uri = Uri.fromFile(File(app.cacheDir, name).apply { writeBytes(bytes) })

    private fun sha(bytes: ByteArray) = MessageDigest.getInstance("SHA-256").digest(bytes).joinToString("") { "%02x".format(it) }

    private fun sent() = server.requestsTo("POST", "/api/sessions/$session/screens")

    @Test
    fun picturesGoAtTheirPlacesAsAddedByHandAndAreNotOfferedAgain() {
        val first = png()
        val shots = listOf(
            CallShot(file("a.png", first), start + 12_000, 12_000),
            CallShot(file("b.png", png(30, 30)), start + 95_000, 95_000)
        )
        val result = runBlocking { ScreenUpload.add(app, app.graph.api()!!, session, shots) }
        assertEquals(2, result.added.size)
        assertEquals(0, result.failed)
        val (one, two) = sent()
        assertEquals("12000", field(one, "at_ms"))
        assertEquals("95000", field(two, "at_ms"))
        assertEquals("manual", field(one, "trigger"))
        assertEquals("40", field(one, "width"))
        assertEquals("20", field(one, "height"))
        assertEquals("the picture as it is", sha(first), field(one, "sha256"))
        assertTrue(one.body!!.string(Charsets.ISO_8859_1).contains("Content-Type: image/png"))
        assertEquals(shots.map { it.uri.toString() }.toSet(), CallShotsStore.added(app, session))
        val again = CallScreenshots.merge(shots, emptyList(), CallShotsStore.added(app, session))
        assertEquals("added ones are not offered again", emptyList<CallShot>(), again)
    }

    @Test
    fun aPictureTooBigForTheServerGoesAsAJpegSmallEnough() {
        // Noise does not compress: a 1500 × 1500 PNG of it is over 3 MB.
        val random = java.util.Random(7)
        val noisy = Bitmap.createBitmap(1500, 1500, Bitmap.Config.ARGB_8888)
        val pixels = IntArray(1500 * 1500) { random.nextInt() or (0xFF shl 24) }
        noisy.setPixels(pixels, 0, 1500, 0, 0, 1500, 1500)
        val big = ByteArrayOutputStream().also { noisy.compress(Bitmap.CompressFormat.PNG, 100, it) }.toByteArray()
        assertTrue("the picture is over 3 MB", big.size > ScreenUpload.MAX_BYTES)
        val ready = ScreenUpload.prepare(big)!!
        assertEquals("image/jpeg", ready.mime)
        assertTrue(ready.bytes.size <= ScreenUpload.MAX_BYTES)
        assertEquals("image/jpeg", ScreenUpload.typeOf(ready.bytes))
        assertTrue(ready.width in 1..1500 && ready.height in 1..1500)
        val small = png()
        assertArrayEquals("a small one goes as it is", small, ScreenUpload.prepare(small)!!.bytes)
        assertNull("not a picture", ScreenUpload.prepare("%PDF-1.7 hello".toByteArray()))
    }

    @Test
    fun aPlanWithoutScreenMomentsStopsAtTheFirst() {
        val refused = FakeServer.json(403, """{"message":"Not in your plan.","code":"feature_not_in_plan"}""")
        server.on("POST", "/api/sessions/$session/screens", refused)
        val shots = (1..3).map { CallShot(file("$it.png", png()), start + it * 1_000L, it * 1_000L) }
        val result = runBlocking { ScreenUpload.add(app, app.graph.api()!!, session, shots) }
        assertTrue(result.notInPlan)
        assertEquals(1, sent().size)
        assertEquals(emptySet<String>(), CallShotsStore.added(app, session))
    }

    @Test
    fun fromTheNotificationThePicturesGoOnceTheRecordingIsOnTheServer() {
        val shots = listOf(CallShot(file("c.png", png()), start + 30_000, 30_000))
        CallPictures.ours = CallShots { id -> if (id == "call-1") shots else emptyList() }
        AddScreenshotsWorker.uploaded(app, "call-1", session)
        val work = WorkManager.getInstance(app).getWorkInfosForUniqueWork("add-screenshots:call-1").get(10, TimeUnit.SECONDS)
        assertTrue("nothing asked for: nothing to send", work.none { it.state == WorkInfo.State.ENQUEUED })

        CallShotsStore.want(app, "call-1", start, 120_000, shots)
        AddScreenshotsWorker.uploaded(app, "call-1", session)
        val queued = WorkManager.getInstance(app).getWorkInfosForUniqueWork("add-screenshots:call-1").get(10, TimeUnit.SECONDS)
        assertTrue("on its way once the recording is on the server", queued.any { it.state == WorkInfo.State.ENQUEUED })

        val worker = TestListenableWorkerBuilder<AddScreenshotsWorker>(app)
            .setInputData(workDataOf("local" to "call-1", "session" to session))
            .build()
        assertEquals(ListenableWorker.Result.success(), runBlocking { worker.doWork() })
        assertEquals("30000", field(sent().single(), "at_ms"))
        assertNull("done", CallShotsStore.wanted(app, "call-1"))
    }

    /** Only the pictures counted when Add was tapped go; one taken since stays on the phone. */
    @Test
    fun onlyThePicturesCountedAtTheTapGoNotOneTakenAfter() {
        val counted = listOf(
            CallShot(file("d.png", png()), start + 10_000, 10_000),
            CallShot(file("e.png", png(30, 30)), start + 20_000, 20_000)
        )
        CallShotsStore.want(app, "call-2", start, 120_000, counted)
        // A third picture of the call's time shows up before the worker runs (a screenshot taken after Add).
        val later = CallShot(file("f.png", png(50, 50)), start + 30_000, 30_000)
        CallPictures.ours = CallShots { id -> if (id == "call-2") counted + later else emptyList() }
        val worker = TestListenableWorkerBuilder<AddScreenshotsWorker>(app)
            .setInputData(workDataOf("local" to "call-2", "session" to session))
            .build()
        assertEquals(ListenableWorker.Result.success(), runBlocking { worker.doWork() })
        assertEquals(listOf("10000", "20000"), sent().map { field(it, "at_ms") })
        assertEquals(counted.map { it.uri.toString() }.toSet(), CallShotsStore.added(app, session))
        assertNull("done", CallShotsStore.wanted(app, "call-2"))
    }

    /** A call deleted for good leaves nothing behind: its Add, its added pictures, its put-away line. */
    @Test
    fun aCallDeletedForGoodLeavesNothingBehind() {
        val shot = CallShot(file("j.png", png()), start + 10_000, 10_000)
        app.storeRecording(id = "call-4")
        app.graph.recordings.update("call-4") { it.copy(state = Decisions.DISCARDING, serverSessionId = session) }
        CallShotsStore.want(app, "call-4", start, 120_000, listOf(shot))
        CallShotsStore.markAdded(app, session, listOf(shot.uri.toString()))
        CallShotsStore.dismiss(app, session)
        runBlocking { Decisions.finishDiscard(app, "call-4") }
        assertNull("deleted", app.graph.recordings.get("call-4"))
        assertNull(CallShotsStore.wanted(app, "call-4"))
        assertEquals(emptySet<String>(), CallShotsStore.added(app, session))
        assertTrue(!CallShotsStore.dismissed(app, session))
    }

    /**
     * Signed out: what was kept for the account's recordings goes, but for the pictures that are still to be added; whether
     * photo access was asked stays the phone's.
     */
    @Test
    fun signingOutForgetsWhatWasKeptForTheAccount() {
        val picked = listOf(CallShot(Uri.parse("file:///b.png"), start + 1_000, 1_000))
        CallShotsStore.markAsked(app)
        CallShotsStore.markAdded(app, session, listOf("file:///a.png"))
        CallShotsStore.dismiss(app, session)
        CallShotsStore.want(app, "call-5", start, 60_000, picked)
        CallShotsStore.clearAccount(app)
        assertTrue(CallShotsStore.asked(app))
        assertEquals(emptySet<String>(), CallShotsStore.added(app, session))
        assertTrue(!CallShotsStore.dismissed(app, session))
        assertEquals(picked, CallShotsStore.wanted(app, "call-5")?.shots)
    }

    /** Written by an older version, which named nobody: whoever is here, and from the next sign-in on the person before. */
    @Test
    fun aPickOfAnOlderVersionBelongsToWhoWasHereWhenSomebodyElseSignsIn() {
        val start = AppClock.millis() - 3_600_000
        val line = "$start,60000\n${start + 1_000},1000,file:///b,c.png"
        app.getSharedPreferences("call_shots", 0).edit().putString("wanted:old", line).commit()
        val picked = CallShotsStore.Wanted(start, 60_000, listOf(CallShot(Uri.parse("file:///b,c.png"), start + 1_000, 1_000)))
        assertEquals(mapOf("old" to picked), CallShotsStore.picks(app))

        val (ana, omar) = listOf("ana@example.com", "omar@example.com").map { Owner.of("https://ledger.example.com", it) }
        CallShotsStore.stamp(app, previous = ana, next = ana)
        assertEquals("the same person", picked, CallShotsStore.wanted(app, "old"))
        CallShotsStore.stamp(app, previous = ana, next = omar)
        CallShotsStore.stamp(app, previous = omar, next = ana)
        assertEquals("hers, also after the next ones", picked.copy(owner = ana), CallShotsStore.wanted(app, "old"))
        CallShotsStore.waits(app, "old", session)
        assertEquals(picked.copy(owner = ana, sessionId = session), CallShotsStore.wanted(app, "old"))
    }

    /** Nobody came back for them: 90 days after the tap they are forgotten, and with them whose they were. */
    @Test
    fun picksAreForgottenAfter90Days() {
        val tapped = Instant.parse("2026-11-01T10:00:00Z")
        fun after(days: Long, ms: Long = 0) = AppClock.fix(tapped.plus(Duration.ofDays(days)).plusMillis(ms), ZoneOffset.UTC)
        val shot = listOf(CallShot(Uri.parse("file:///b.png"), start, 0))
        after(0)
        // Of a call of long ago: the tap counts.
        CallShotsStore.want(app, "call-8", start, 60_000, shot, owner = Owner.of(server.baseUrl, "ana@example.com"))
        after(90)
        CallShotsStore.waits(app, "call-8", session)
        assertEquals(setOf("call-8"), CallShotsStore.picks(app).keys)

        after(90, ms = 1)
        assertEquals(emptySet<String>(), CallShotsStore.picks(app).keys)
        assertEquals("nothing of it is left", emptyMap<String, Any>(), app.getSharedPreferences("call_shots", 0).all)
    }

    /** After a sync: what was kept for recordings gone from the Library (the bin's included) and the phone goes. */
    @Test
    fun aSyncForgetsWhatWasKeptForRecordingsGoneForGood() {
        val shot = listOf(CallShot(Uri.parse("file:///b.png"), start + 1_000, 1_000))
        CallShotsStore.markAdded(app, session, listOf("file:///a.png"))
        CallShotsStore.markAdded(app, "01JGONEFORGOOD000000000000", listOf("file:///c.png"))
        CallShotsStore.dismiss(app, "01JGONEFORGOOD000000000000")
        CallShotsStore.want(app, "call-6", start, 60_000, shot)
        CallShotsStore.want(app, "call-gone", start, 60_000, shot)
        val (here, other) = listOf("here@example.com", "other@example.com").map { Owner.of(server.baseUrl, it) }
        CallShotsStore.want(app, "call-own", start, 60_000, shot, owner = here)
        CallShotsStore.want(app, "call-theirs", start, 60_000, shot, owner = other)
        CallShotsStore.prune(app, sessions = setOf(session), localIds = setOf("call-6"), reader = here)
        assertEquals(setOf("file:///a.png"), CallShotsStore.added(app, session))
        assertEquals(emptySet<String>(), CallShotsStore.added(app, "01JGONEFORGOOD000000000000"))
        assertTrue(!CallShotsStore.dismissed(app, "01JGONEFORGOOD000000000000"))
        assertTrue(CallShotsStore.wanted(app, "call-6") != null)
        assertEquals("somebody else's Library knows of theirs", setOf("call-6", "call-theirs"), CallShotsStore.picks(app).keys)
    }

    /** Pictures picked after the call was sent go to its recording, though the sheet opened before it had one. */
    @Test
    fun picturesPickedAfterTheCallWasSentGoToItsRecording() {
        val opened = app.storeRecording(id = "call-7", state = "pending_decision", startedAt = "2023-11-14T22:13:20Z", durationMs = 120_000)
        app.graph.recordings.update("call-7") { it.copy(state = "uploaded", serverSessionId = session) }
        val shot = CallShot(file("m.png", png()), start + 10_000, 10_000)
        runBlocking { AddScreenshotsWorker.want(app, opened, listOf(shot)) }
        val work = WorkManager.getInstance(app).getWorkInfosForUniqueWork(AddScreenshotsWorker.workName("call-7")).get()
        assertEquals("one job, for the recording on the server", 1, work.size)
    }

    /** A picture counted at the tap and deleted since is left out, never tried again and again. */
    @Test
    fun aPictureDeletedSinceTheTapIsLeftOutNotTriedAgain() {
        val kept = CallShot(file("g.png", png()), start + 10_000, 10_000)
        val gone = CallShot(Uri.fromFile(File(app.cacheDir, "deleted.png")), start + 20_000, 20_000)
        CallShotsStore.want(app, "call-3", start, 120_000, listOf(kept, gone))
        val worker = TestListenableWorkerBuilder<AddScreenshotsWorker>(app)
            .setInputData(workDataOf("local" to "call-3", "session" to session))
            .build()
        assertEquals(ListenableWorker.Result.success(), runBlocking { worker.doWork() })
        assertEquals(listOf("10000"), sent().map { field(it, "at_ms") })
        val result = runBlocking { ScreenUpload.add(app, app.graph.api()!!, session, listOf(gone)) }
        assertEquals(1, result.gone)
        assertEquals("gone is not a failure to try again", 0, result.failed)
    }

    /**
     * A 50 or 200 megapixel photo is read at most 4 096 pixels a side (never at half its size, which
     * runs the phone out of memory), and a picture the phone has no memory for fails on its own, without a crash.
     */
    @Test
    fun aHugePhotoIsReadSmallAndOneThePhoneCannotHoldFailsAlone() {
        assertEquals("200 MP: a quarter", 4, ScreenUpload.sampleFor(16_320, 12_240))
        assertEquals("50 MP: a half", 2, ScreenUpload.sampleFor(8_160, 6_120))
        assertEquals(1, ScreenUpload.sampleFor(4_096, 2_000))
        assertEquals(2, ScreenUpload.sampleFor(4_097, 2_000))
        val random = java.util.Random(9)
        val noisy = Bitmap.createBitmap(1500, 1500, Bitmap.Config.ARGB_8888)
        noisy.setPixels(IntArray(1500 * 1500) { random.nextInt() or (0xFF shl 24) }, 0, 1500, 0, 0, 1500, 1500)
        val big = ByteArrayOutputStream().also { noisy.compress(Bitmap.CompressFormat.PNG, 100, it) }.toByteArray()
        val saved = ScreenUpload.decode
        try {
            ScreenUpload.decode = { _, _ -> throw OutOfMemoryError("test") }
            assertNull(ScreenUpload.prepare(big))
            val shots = listOf(CallShot(file("h.png", big), start + 1_000, 1_000), CallShot(file("i.png", png()), start + 2_000, 2_000))
            val result = runBlocking { ScreenUpload.add(app, app.graph.api()!!, session, shots) }
            assertEquals(1, result.failed)
            assertEquals("the next picture still goes", 1, result.added.size)
        } finally {
            ScreenUpload.decode = saved
        }
    }
}
