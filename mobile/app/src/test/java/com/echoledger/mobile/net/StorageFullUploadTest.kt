package com.echoledger.mobile.net

import androidx.work.ListenableWorker
import androidx.work.WorkInfo
import androidx.work.WorkManager
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.StorageInfoDto
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.DEFAULT_RECORDING_ID
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * The safety net when the account's storage is full (STO-C): a refused upload keeps the recording on this phone, never
 * deleted and never retried in a loop, until `GET /api/v1/storage` shows room; other server errors still retry.
 */
class StorageFullUploadTest : AppTest() {
    private val id = DEFAULT_RECORDING_ID

    private val full507 = """{"message":"Storage full: new recordings can't be saved to your account. Free up space or get more storage.",
        "code":"storage_full","limit":"storage_bytes","used_bytes":2147483648,"total_bytes":2147483648,
        "incoming_bytes":5242880,"level":"full","full_device_days":7,"actions":["free_up","get_more"]}"""

    @Before
    fun pair() {
        runBlocking { app.pairLocally(server) }
    }

    private fun run(): ListenableWorker.Result {
        val worker = TestListenableWorkerBuilder<UploadWorker>(app).setInputData(workDataOf("recording_id" to id)).build()
        val future = worker.startWork()
        pumpUntil("the upload worker to finish") { future.isDone }
        return future.get()
    }

    private fun work(): List<WorkInfo> = WorkManager.getInstance(app).getWorkInfosForUniqueWork("upload-$id").get(10, TimeUnit.SECONDS)

    private fun recording() = app.graph.recordings.get(id)

    @Test
    fun `507 storage full keeps the recording on this phone and stops without a retry`() {
        app.storeRecording(id = id)
        server.on("POST", "/api/sessions", FakeServer.json(507, full507))

        assertEquals(ListenableWorker.Result.success(), run())

        val kept = recording()!!
        assertEquals(StorageRules.HELD, kept.state)
        assertEquals(UploadWorker.STORAGE_FULL, kept.lastError)
        assertNotNull(kept.storageHeldAt)
        assertEquals(7, kept.storageHeldDays)
        assertTrue("never deleted", app.graph.recordings.encryptedFile(id).exists())
        assertEquals("asked once", 1, server.requestsTo("POST", "/api/sessions").size)
        assertTrue("nothing waits to send it again", work().none { it.state == WorkInfo.State.ENQUEUED })
    }

    @Test
    fun `the first time held stays when it is refused again`() {
        app.storeRecording(id = id)
        app.graph.recordings.update(id) { it.copy(state = StorageRules.HELD, storageHeldAt = 1_000L) }
        app.graph.recordings.update(id) { it.copy(state = "queued") }
        server.on("POST", "/api/sessions", FakeServer.json(507, full507))

        assertEquals(ListenableWorker.Result.success(), run())

        assertEquals(1_000L, recording()!!.storageHeldAt)
        assertEquals(StorageRules.HELD, recording()!!.state)
    }

    @Test
    fun `older answers for a full storage hold it the same way`() {
        app.storeRecording(id = id)
        server.on("POST", "/api/sessions", FakeServer.json(403, """{"message":"Storage limit reached","code":"storage_limit_reached"}"""))
        assertEquals(ListenableWorker.Result.success(), run())
        assertEquals(StorageRules.HELD, recording()!!.state)

        app.graph.recordings.update(id) { it.copy(state = "queued") }
        server.on(
            "POST",
            "/api/sessions",
            FakeServer.json(403, """{"message":"Storage full","code":"limit_reached","limit":"storage_bytes","full_device_days":3}""")
        )
        assertEquals(ListenableWorker.Result.success(), run())
        assertEquals(StorageRules.HELD, recording()!!.state)
        assertEquals(3, recording()!!.storageHeldDays)
    }

    @Test
    fun `another plan limit still fails the upload as before`() {
        app.storeRecording(id = id)
        server.on(
            "POST",
            "/api/sessions",
            FakeServer.json(403, """{"message":"Daily uploads reached","code":"limit_reached","limit":"recordings_per_day"}""")
        )
        assertEquals(ListenableWorker.Result.failure(), run())
        assertEquals("failed", recording()!!.state)
    }

    @Test
    fun `a server error still retries and is never held`() {
        app.storeRecording(id = id)
        server.on("POST", "/api/sessions", FakeServer.json(500, """{"message":"Server Error"}"""))

        assertEquals(ListenableWorker.Result.retry(), run())
        assertEquals("queued", recording()!!.state)
        assertNull(recording()!!.storageHeldAt)
    }

    private fun storage(level: String, total: Long?, free: Long?) =
        StorageInfoDto(usedBytes = 100, totalBytes = total, freeBytes = free, level = level, fullDeviceDays = 7)

    @Test
    fun `a held recording goes again once the storage has room for it`() {
        app.storeRecording(id = id)
        app.graph.recordings.update(id) { it.copy(state = StorageRules.HELD, storageHeldAt = 1_000L) }
        val size = recording()!!.plainSize

        StorageWatch.take(app, storage("full", 2 * StorageRules.GB, 0))
        assertEquals("still full: it stays", StorageRules.HELD, recording()!!.state)
        assertTrue(work().isEmpty())

        StorageWatch.take(app, storage("urgent", 2 * StorageRules.GB, size - 1))
        assertEquals("no room for it yet", StorageRules.HELD, recording()!!.state)

        StorageWatch.take(app, storage("warning", 2 * StorageRules.GB, size))
        assertEquals("queued", recording()!!.state)
        assertEquals(WorkInfo.State.ENQUEUED, work().single().state)
    }

    @Test
    fun `unlimited storage sends every held recording`() {
        app.storeRecording(id = id)
        app.graph.recordings.update(id) { it.copy(state = StorageRules.HELD, storageHeldAt = 1_000L) }

        StorageWatch.take(app, storage("ok", total = null, free = null))

        assertEquals("queued", recording()!!.state)
        assertEquals(WorkInfo.State.ENQUEUED, work().single().state)
    }

    @Test
    fun `the storage is read from the server, and an older server shows nothing new`() {
        server.on(
            "GET",
            "/api/v1/storage",
            FakeServer.json(
                200,
                """{"data":{"used_bytes":1932735283,"total_bytes":2147483648,"free_bytes":214748365,"percent":90.0,
                "level":"warning","hours_left":14.6,"bytes_per_hour":14680064,
                "breakdown":{"audio":1800000000,"screens":100000000,"files":20000000,"trash":12735283},
                "plan":{"key":"free","name":"Free","storage_bytes":2147483648},"bonus_bytes":0,"addon_bytes":0,
                "addons_allowed":false,"full_device_days":7,"levels":{"notice":80,"warning":90,"urgent":95,"full":100},
                "text":"1.8 GB of 2 GB used"}}"""
            )
        )
        val read = runBlocking { StorageWatch.refresh(app) }!!
        assertEquals("warning", read.level)
        assertEquals(14.6, read.hoursLeft!!, 0.0)
        assertEquals("Free", read.plan?.name)
        assertEquals(read, StorageWatch.info.value)

        server.on("GET", "/api/v1/storage", FakeServer.json(404, """{"message":"Not found"}"""))
        assertNull(runBlocking { StorageWatch.refresh(app) })
        assertNull(StorageWatch.info.value)
    }

    @Test
    fun `free up previews, then does it and takes the new storage`() {
        val items = """"items":{"old_audio":{"count":3,"bytes":31457280,"frees_now":false,"permanent":false},
            "large_imports":{"count":1,"bytes":26214400,"frees_now":false,"permanent":false},
            "empty_trash":{"count":2,"bytes":8388608,"frees_now":true,"permanent":true}},"total":{"count":6,"bytes":66060288}"""
        server.on("POST", "/api/v1/storage/free-up") { request ->
            val preview = request.bodyText().contains("\"preview\":true")
            FakeServer.json(
                200,
                if (preview) {
                    """{"data":{"preview":true,$items}}"""
                } else {
                    """{"data":{"preview":false,$items,"storage":{"used_bytes":10,"total_bytes":2147483648,"free_bytes":2147483638,"level":"ok"}}}"""
                }
            )
        }
        server.on("GET", "/api/library", FakeServer.json(200, com.echoledger.mobile.testsupport.ServerFixtures.libraryPage(emptyList())))

        val preview = runBlocking { StorageWatch.freeUp(app, preview = true, oldAudioDays = 30, largeImports = true, emptyTrash = true) }
        assertEquals(3, preview.items.oldAudio.count)
        assertTrue(preview.items.emptyTrash.permanent)
        assertNull("a preview changes nothing", StorageWatch.info.value)
        val sent = server.requestsTo("POST", "/api/v1/storage/free-up").first().bodyText()
        assertTrue(sent, sent.contains("\"old_audio_days\":30"))
        // The server keeps its own size for large imports.
        assertFalse(sent, sent.contains("large_min_mb"))

        runBlocking { StorageWatch.freeUp(app, preview = false, oldAudioDays = null, largeImports = false, emptyTrash = true) }
        assertEquals("ok", StorageWatch.info.value?.level)
        val done = server.requestsTo("POST", "/api/v1/storage/free-up").last().bodyText()
        assertTrue(done, done.contains("\"old_audio_days\":null") && done.contains("\"empty_trash\":true"))
    }

    @Test
    fun `restore audio brings it back, or says it is gone for good`() {
        server.on("GET", "/api/library", FakeServer.json(200, com.echoledger.mobile.testsupport.ServerFixtures.libraryPage(emptyList())))
        server.on(
            "POST",
            "/api/sessions/s1/audio/restore",
            FakeServer.json(
                200,
                """{"data":{"id":"s1","audio_deleted_at":null,"updated_at":"2026-12-14T10:00:00Z"},
                "storage":{"used_bytes":5,"total_bytes":100,"free_bytes":95,"level":"ok"}}"""
            )
        )
        StorageWatch.markAudioInTrash("s1")
        val back = runBlocking { StorageWatch.restoreAudio(app, "s1") }
        assertTrue(back is StorageWatch.Restored.Back)
        assertFalse("s1" in StorageWatch.audioInTrash.value)
        assertEquals(95L, StorageWatch.info.value?.freeBytes)

        server.on("POST", "/api/sessions/s2/audio/restore", FakeServer.json(409, """{"message":"Gone","code":"audio_gone"}"""))
        assertEquals(StorageWatch.Restored.Gone, runBlocking { StorageWatch.restoreAudio(app, "s2") })
    }

    @Test
    fun `every request says which version of the app sent it`() {
        server.on("GET", "/api/v1/storage", FakeServer.json(200, """{"data":{"used_bytes":5,"total_bytes":100,"level":"ok"}}"""))
        server.on("GET", "/api/library", FakeServer.json(200, com.echoledger.mobile.testsupport.ServerFixtures.libraryPage(emptyList())))
        runBlocking { StorageWatch.refresh(app) }
        runBlocking { app.graph.library.refresh() }
        val sent = server.requestsTo("GET", "/api/v1/storage") + server.requestsTo("GET", "/api/library")
        assertTrue(sent.isNotEmpty())
        sent.forEach { assertEquals(com.echoledger.mobile.BuildConfig.VERSION_NAME, it.headers["X-App-Version"]) }
    }

    @Test
    fun `when the storage read says room but the upload is refused again, held recordings wait for more room and the backoff`() {
        val gb = StorageRules.GB
        val min = 60_000L
        var now = 50 * StorageRules.DAY_MS
        StorageWatch.clock = { now }
        app.storeRecording(id = id)
        server.on("POST", "/api/sessions", FakeServer.json(507, full507))
        server.on("GET", "/api/v1/storage", FakeServer.json(404, """{"message":"Not found"}"""))
        run()
        assertEquals(StorageRules.HELD, recording()!!.state)
        val size = recording()!!.plainSize
        fun read(used: Long) = StorageWatch.take(
            app,
            StorageInfoDto(
                usedBytes = used,
                totalBytes = 2 * gb,
                freeBytes = 2 * gb - used + 10 * size,
                level = "urgent",
                fullDeviceDays = 7
            )
        )

        // The read leaves out uploads still under way: it says there's room, but nothing was freed since the refusal.
        now += 30 * min
        read(2 * gb)
        assertEquals(StorageRules.HELD, recording()!!.state)

        // Space freed: it goes again.
        read(gb)
        assertEquals("queued", recording()!!.state)

        // Refused again with no more room than before: the wait doubles to 4 minutes.
        run()
        assertEquals(StorageRules.HELD, recording()!!.state)
        assertEquals(2, server.requestsTo("POST", "/api/sessions").size)
        now += 3 * min
        read(gb)
        assertEquals("the wait hasn't passed", StorageRules.HELD, recording()!!.state)
        now += min
        read(2 * gb)
        assertEquals("no more room than at the refusal", StorageRules.HELD, recording()!!.state)
        read(gb)
        assertEquals("queued", recording()!!.state)
    }
}
