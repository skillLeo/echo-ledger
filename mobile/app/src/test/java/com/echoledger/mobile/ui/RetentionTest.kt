package com.echoledger.mobile.ui

import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.data.BinItemDto
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.StorageDto
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import java.time.Instant
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Keep, the 48-hour undo bin and the storage meter on the phone (B17). */
class RetentionTest : ScreenTest() {
    @Test
    fun `sizes and erase times read plainly`() {
        // As every size in the apps (StorageRules.size): never B or KB, at least 0.1 MB.
        assertEquals("0.1 MB", fileSize(512))
        assertEquals("0.1 MB", fileSize(1536))
        assertEquals("3 GB", fileSize(3L * 1024 * 1024 * 1024))
        val now = Instant.parse("2026-10-28T10:00:00Z")
        assertEquals("erased in 5 hours", eraseIn("2026-10-28T15:30:00+00:00", now))
        assertEquals("erased in 1 hour", eraseIn("2026-10-28T11:10:00+00:00", now))
        assertEquals("erased soon", eraseIn("2026-10-28T10:20:00+00:00", now))
        // Nobody counts 165 hours: from two days on the day it goes, as a calendar counts it.
        fun after(hours: Long, from: Instant = now) = eraseIn(from.plusSeconds(hours * 3600).toString(), from)
        assertEquals(listOf("erased in 7 days", "erased in 47 hours", "erased in 2 days"), listOf(after(165), after(47), after(48)))
        assertEquals("erased in 2 days" to "erased in 3 days", after(60) to after(60, Instant.parse("2026-10-28T20:00:00Z")))
        assertEquals("erased soon", eraseIn(null, now))
    }

    @Test
    fun `keep, the bin, restore, erase and storage go to the server`() {
        runBlocking { app.pairLocally(server) }
        val id = ServerFixtures.SESSION_ID
        server.on("PATCH", "/api/sessions/$id", FakeServer.json(200, """{"data":{}}"""))
        server.on(
            "GET",
            "/api/bin",
            FakeServer.json(
                200,
                """{"data":[{"id":"$id","title":"Acme kickoff","deleted_at":"2026-10-28T09:00:00+00:00","erase_at":"2026-10-30T09:00:00+00:00"}]}"""
            )
        )
        server.on("POST", "/api/sessions/$id/restore", FakeServer.json(200, """{"data":{}}"""))
        server.on("DELETE", "/api/bin/x", FakeServer.json(404, """{"code":"session_not_found","message":"Session not found."}"""))
        server.on(
            "GET",
            "/api/storage",
            FakeServer.json(
                200,
                """{"recordings_bytes":2048,"recordings_count":2,"disk_free_bytes":null,"disk_total_bytes":null,"retention_days":14}"""
            )
        )

        assertTrue(runBlocking { vm.organise(id, keep = true) })
        assertEquals("""{"keep":true}""", server.requestsTo("PATCH", "/api/sessions/$id").single().bodyText())
        assertEquals("Acme kickoff", runBlocking { vm.bin() }.single().title)
        assertTrue(runBlocking { vm.restore(id) })
        assertFalse(runBlocking { vm.eraseNow("x") })
        assertEquals("Session not found.", vm.message.value)
        val storage = runBlocking { vm.storage() }!!
        assertEquals(14, storage.retentionDays)
        assertNull(storage.diskTotalBytes)
    }

    /** Empty Trash erases each recording in it; one the server refuses stays, and the count says so. */
    @Test
    fun `emptying the trash erases each recording and counts what went`() {
        runBlocking { app.pairLocally(server) }
        server.on("DELETE", "/api/bin/01JA", FakeServer.empty(204))
        server.on("DELETE", "/api/bin/01JB", FakeServer.json(404, """{"code":"session_not_found","message":"Session not found."}"""))
        server.on("DELETE", "/api/bin/01JC", FakeServer.empty(204))
        com.echoledger.mobile.calls.CallShotsStore.markAdded(app, "01JA", listOf("file:///shots/1.png"))
        assertEquals(2, runBlocking { vm.emptyTrash(listOf("01JA", "01JB", "01JC")) })
        assertEquals(1, server.requestsTo("DELETE", "/api/bin/01JB").size)
        assertEquals(emptySet<String>(), com.echoledger.mobile.calls.CallShotsStore.added(app, "01JA"))
    }

    @Test
    fun `empty trash asks first with the count and is there only while trash holds something`() {
        val items = androidx.compose.runtime.mutableStateOf(listOf(BinItemDto("01JA", "Acme kickoff"), BinItemDto("01JB", "Weekly call")))
        var emptied = 0
        compose.setContent {
            val english = com.echoledger.mobile.ui.v2.theme.EchoLanguage.English
            com.echoledger.mobile.ui.v2.theme.EchoV2Theme(darkTheme = false, language = english) {
                com.echoledger.mobile.ui.v2.library.V2TrashContent(items.value, 48, {}, {}, {}, onEmpty = { emptied++ })
            }
        }
        compose.onNodeWithText("Empty Trash").performClick()
        compose.onNodeWithText("Empty the Trash?").assertExists()
        compose.onNodeWithText("2 recordings and their transcripts are erased from the server. This can't be undone.").assertExists()
        compose.onNodeWithText("Cancel").performClick()
        assertEquals(0, emptied)
        compose.onNodeWithText("Empty Trash").performClick()
        compose.onNode(
            androidx.compose.ui.test.hasText("Empty Trash") and androidx.compose.ui.test.hasAnyAncestor(androidx.compose.ui.test.isDialog())
        ).performClick()
        assertEquals(1, emptied)
        items.value = emptyList()
        compose.waitForIdle()
        compose.onNodeWithText("Empty Trash").assertDoesNotExist()
    }

    /** Erased for good, what the phone kept about the recording's call pictures (MOM-03) goes too. */
    @Test
    fun `erasing a recording forgets its call pictures`() {
        runBlocking { app.pairLocally(server) }
        val id = ServerFixtures.SESSION_ID
        server.on("DELETE", "/api/bin/$id", FakeServer.empty(204))
        com.echoledger.mobile.calls.CallShotsStore.markAdded(app, id, listOf("file:///shots/1.png"))
        com.echoledger.mobile.calls.CallShotsStore.dismiss(app, id)
        assertTrue(runBlocking { vm.eraseNow(id) })
        assertEquals(emptySet<String>(), com.echoledger.mobile.calls.CallShotsStore.added(app, id))
        assertFalse(com.echoledger.mobile.calls.CallShotsStore.dismissed(app, id))
    }

    @Test
    fun `trash restores and erases after a second tap`() {
        val items = mutableListOf(
            BinItemDto("s1", "Acme kickoff", eraseAt = Instant.now().plusSeconds(5 * 3600 + 60).toString()),
            BinItemDto("s2", "Old call", NamedRef("c1", "Acme"), eraseAt = Instant.now().plusSeconds(30 * 3600).toString())
        )
        val restored = mutableListOf<String>()
        val erased = mutableListOf<String>()
        show {
            BinSection(load = { Result.success(items.toList()) }, restore = {
                restored += it
                items.removeAll { b -> b.id == it }
                true
            }, erase = {
                erased += it
                items.removeAll { b -> b.id == it }
                true
            }, onClose = {})
        }
        pumpUntil("the bin to load") { runCatching { compose.onNodeWithText("Acme kickoff").assertExists() }.isSuccess }
        compose.onNodeWithText("erased in 5 hours").assertExists()
        compose.onAllNodesWithTextFirst("Restore").performClick()
        pumpUntil("the first to be restored") { restored == listOf("s1") }
        compose.onNodeWithText("Delete now").performClick()
        compose.waitForIdle()
        assertTrue(erased.isEmpty())
        compose.onNodeWithText("Erase now").performClick()
        pumpUntil("the second to be erased") { erased == listOf("s2") }
        pumpUntil("the bin to be empty") {
            runCatching { compose.onNodeWithText("Nothing deleted in the last 7 days.").assertExists() }.isSuccess
        }
    }

    @Test
    fun `storage shows the plan's meter and the retention, never the server's disk (P-023)`() {
        val gb = 1024L * 1024 * 1024
        show {
            StorageSection(
                load = { StorageDto(3L * gb, 42, 25L * gb, 100L * gb, 14) },
                planStorage = com.echoledger.mobile.data.LimitDto(limit = 10L * gb, used = 3L * gb),
                keepHours = 72
            )
        }
        pumpUntil("storage to load") {
            runCatching { compose.onNodeWithText("Recordings on the server: 3 GB in 42 files.").assertExists() }.isSuccess
        }
        compose.onNodeWithContentDescription("Plan storage used").assertExists()
        compose.onNodeWithText("Your plan's storage: 3 GB of 10 GB").assertExists()
        compose.onNodeWithText(
            "Recordings are deleted after 14 days unless kept. Deleted recordings can be restored for 3 days."
        ).assertExists()
        compose.onAllNodesWithText("disk", substring = true).assertCountEquals(0)
        compose.onAllNodesWithText("25 GB", substring = true).assertCountEquals(0)
    }

    private fun androidx.compose.ui.test.junit4.ComposeContentTestRule.onAllNodesWithTextFirst(text: String) =
        onAllNodes(androidx.compose.ui.test.hasText(text))[0]
}
