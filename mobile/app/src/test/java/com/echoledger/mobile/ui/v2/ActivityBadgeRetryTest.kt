package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.calls.MissedItem
import com.echoledger.mobile.calls.MissedReason
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.ActivityGroupDto
import com.echoledger.mobile.data.ActivityItemDto
import com.echoledger.mobile.data.ActivityResponse
import com.echoledger.mobile.data.BadgeDto
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.notify.RetryAllRuns
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.settle
import com.echoledger.mobile.ui.ActivityBadge
import com.echoledger.mobile.ui.v2.activity.ActivityActions
import com.echoledger.mobile.ui.v2.activity.RetryAllOutcome
import com.echoledger.mobile.ui.v2.activity.V2ActivityContent
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.ActivityBell
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.io.File
import java.time.LocalDate
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * UX-08 on the phone (BE-02 to BE-04, contract 2.0.0-r and -v): Activity's one number is the server's (`GET /api/badge`,
 * the same as on the desktop and the web console) plus what only this phone knows; uploads that didn't finish are one
 * line with Retry all, run once on each device; an upload that reached the server reads Uploaded, a repeated item says
 * how often, and the server's own problem has its words.
 */
class ActivityBadgeRetryTest : ScreenTest() {
    private val today = LocalDate.parse("2026-11-26")

    private fun item(
        id: String,
        kind: String,
        read: Boolean = false,
        resolved: Boolean = false,
        group: String? = null,
        repeat: Int = 1,
        title: String = "Upload failed — retry",
        session: String? = "s-$id"
    ) = ActivityItemDto(
        id = id, kind = kind, title = title, body = "Rehman and Sons Textiles", sessionId = session, read = read,
        at = "2026-11-26T09:00:00Z", repeatCount = repeat, group = group, resolved = resolved
    )

    private fun rec(
        id: String,
        state: String,
        session: String? = null,
        owner: Owner? = null,
        endPending: Boolean = false,
        startedAt: String = "2026-11-26T08:00:00Z",
        sessionGone: Boolean = false
    ) = LocalRecording(
        id = id, sourceApp = "whatsapp", startedAt = startedAt, endedAt = "2026-11-26T08:01:00Z", durationMs = 60_000,
        mime = "audio/ogg", codec = "opus", channels = 1, sampleRate = 48_000, plainSize = 1, sha256 = "x", state = state,
        serverSessionId = session, owner = owner, endPending = endPending, sessionGone = sessionGone
    )

    private fun missed(ref: String, serverId: String? = null, read: Boolean = false) = MissedItem(
        ref = ref, app = "whatsapp", startedAtMs = 0, durationS = 60, reason = MissedReason.MIC_BUSY.wire,
        detail = MissedReason.MIC_BUSY.detail, foundAtMs = 0, serverId = serverId, read = read
    )

    @Test
    fun theNumberIsTheServersPlusTheCallsOnlyThisPhoneKnows() {
        val pending = listOf(
            rec("w1", "pending_decision"),
            // The server has a session for this call (captions were on): it counts it already.
            rec("w2", "pending_decision", session = "s-w2"),
            rec("f1", "failed")
        )
        val missed = listOf(missed("m1"), missed("m2", serverId = "srv-m2"), missed("m3", read = true))
        val bell = ActivityBadge.bell(BadgeDto(count = 4, label = "4", tone = "accent"), null, missed, pending)
        // 4 from the server, the waiting call it has no session for, the missed call it was never told of.
        assertEquals(6, bell.count)
        assertFalse(bell.failed)
        assertTrue(ActivityBadge.bell(BadgeDto(count = 1, label = "1", tone = "danger"), null, emptyList(), emptyList()).failed)
    }

    @Test
    fun withoutTheServersNumberItIsCountedHereByTheServersRules() {
        val items = listOf(
            item("a1", "upload_failed"),
            // Over (it reached the server): counts no more.
            item("a2", "upload_failed", resolved = true),
            item("a3", "upgrade_approved", title = "Your upgrade was approved"),
            item("a4", "missed_recording", title = "Missed recording"),
            item("a5", "server_problem", title = "Uploads are failing: the server's PHP is missing sodium", session = null),
            item("a6", "transcript_ready", title = "Transcript ready"),
            item("a7", "transcript_failed", read = true, title = "Transcription failed")
        )
        val bell = ActivityBadge.bell(null, items, emptyList(), listOf(rec("w1", "pending_decision", session = "s-w1")))
        assertEquals("an unresolved failure, an upgrade answer, a missed call, the server's problem, every waiting call", 5, bell.count)
        assertTrue("a failed upload is a failure", bell.failed)
        // The server's own problem counts, but is not a failure: not red.
        assertFalse(ActivityBadge.bell(null, listOf(items[4]), emptyList(), emptyList()).failed)
        assertEquals("99", ActivityBadge.label(99))
        assertEquals("99+", ActivityBadge.label(100))
    }

    @Test
    fun theBellSaysWhenSomethingFailed() {
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                ActivityBell(ActivityBadge.Bell(count = 6, failed = true)) {}
            }
        }
        val named = SemanticsMatcher("named") {
            it.config.getOrNull(SemanticsProperties.ContentDescription)?.any { d -> d == "Activity, 6 need you, something failed" } == true
        }
        compose.onNode(named and hasClickAction()).assertExists()
    }

    @Test
    fun aFailedReadKeepsTheLastNumberAnOlderServerCountsHereAndAnotherAccountStartsAgain() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/badge", FakeServer.json(200, """{"count": 7, "label": "7", "tone": "danger"}"""))
        vm.refreshBadge()
        pumpUntil("read") { vm.badge.value?.count == 7 }
        // A blip (the server busy): the last number stays, it never jumps to the count made here.
        server.on("GET", "/api/badge", FakeServer.json(500, """{"message":"x"}"""))
        val blip = vm.refreshBadge()
        pumpUntil("answered") { blip.isCompleted }
        assertEquals(7, vm.badge.value?.count)
        // A server older than the badge: counted here.
        server.on("GET", "/api/badge", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        vm.refreshBadge()
        pumpUntil("older server") { vm.badge.value == null }
        server.on("GET", "/api/badge", FakeServer.json(200, """{"count": 2, "label": "2", "tone": "accent"}"""))
        vm.refreshBadge()
        pumpUntil("read again") { vm.badge.value?.count == 2 }
        // Signed out: no account's number shows for the next one.
        vm.unpair()
        pumpUntil("forgotten") { vm.badge.value == null }
    }

    @Test
    fun aRetryAllRunsOnceOnEachDeviceAndAccount() {
        val runs = RetryAllRuns(File(app.noBackupFilesDir, "retry_all_ran_test.json").also { it.delete() })
        val ana = Owner.of("https://ledger.example.com", "ana@example.com")
        val bilal = Owner.of("https://ledger.example.com", "bilal@example.com")
        // Never pressed yet: remembered as none, so the first real press runs.
        assertFalse(runs.due(ana, null))
        assertTrue(runs.due(ana, "2026-11-26T09:00:00+00:00"))
        runs.ran(ana, "2026-11-26T09:00:00+00:00")
        assertFalse("the same press never runs twice", runs.due(ana, "2026-11-26T09:00:00+00:00"))
        assertTrue("a later one does", runs.due(ana, "2026-11-26T10:00:00+00:00"))
        // An older time written after a newer one never takes its place.
        runs.ran(ana, "2026-11-26T08:00:00+00:00")
        assertFalse(runs.due(ana, "2026-11-26T09:00:00+00:00"))
        // Another account on this phone: its own. The first time seen after a sign-in is learned, not run.
        assertFalse(runs.due(bilal, "2026-11-01T09:00:00+00:00"))
        assertFalse(runs.due(bilal, "2026-11-01T09:00:00+00:00"))
        assertTrue(runs.due(bilal, "2026-11-02T09:00:00+00:00"))
    }

    @Test
    fun aRetryAllFromAnotherDeviceRetriesThisPhonesFailedUploadsOnce() {
        File(app.noBackupFilesDir, "retry_all_ran.json").delete()
        runBlocking { app.pairLocally(server) }
        val me = runBlocking { app.graph.settings.current() }.let { Owner.of(it.serverUrl!!, null) }
        runBlocking { app.graph.settings.update { it.copy(account = me) } }
        val elsewhere = Owner.of("https://other.example.com", "someone@example.com")
        app.graph.recordings.save(rec("f1", "failed", owner = me))
        app.graph.recordings.save(rec("f2", "failed", owner = elsewhere))
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data": [], "unread_count": 0, "retry_requested_at": null}"""))
        settle { vm.activity() }
        val pressed = """{"data": [], "unread_count": 0, "retry_requested_at": "2026-11-26T09:00:00+00:00"}"""
        server.on("GET", "/api/activity", FakeServer.json(200, pressed))
        settle { vm.activity() }
        pumpUntil("retried") { app.graph.recordings.get("f1")?.state == "queued" }
        assertEquals("another account's recording waits for it", "failed", app.graph.recordings.get("f2")?.state)
        // Failed again, the same press is not run a second time.
        app.graph.recordings.save(rec("f1", "failed", owner = me))
        settle { vm.activity() }
        compose.waitForIdle()
        assertEquals("failed", app.graph.recordings.get("f1")?.state)
    }

    private var retried = 0
    private var toasts: com.echoledger.mobile.ui.v2.components.EchoToastState? = null

    private fun uploadGroup(count: Int, sessions: List<String>) =
        ActivityGroupDto(group = "upload_failed", count = count, unread = count, sessionIds = sessions, at = "2026-11-26T09:00:00Z")

    private fun showActivity(
        items: List<ActivityItemDto>,
        groups: List<ActivityGroupDto>?,
        groupItems: List<ActivityItemDto>? = null,
        language: EchoLanguage = EchoLanguage.English,
        failed: List<String> = listOf("f1"),
        outcome: RetryAllOutcome = RetryAllOutcome(requestedAt = "2026-11-26T10:00:00+00:00", here = 1, offline = false)
    ) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState().also { toasts = it }) {
                V2ActivityContent(
                    load = { ActivityResponse(items, items.count { !it.read }) },
                    markRead = { 0 },
                    waiting = emptyList(),
                    failedUploads = failed,
                    failedSessions = setOf("s-a1"),
                    untranscribed = 0,
                    failedTranscripts = 0,
                    skipped = emptyList(),
                    missed = emptyList(),
                    actions = ActivityActions(onOpenRecording = {}, onFix = {}, onOpenUntranscribed = {}),
                    onKeep = {},
                    onDiscard = {},
                    onRetryUploads = {},
                    onRestore = {},
                    onMissedRead = {},
                    onMissedDismiss = {},
                    today = today,
                    loadGroups = { groups },
                    loadGroup = { groupItems },
                    onRetryAll = {
                        retried++
                        outcome
                    }
                )
            }
        }
    }

    private fun await(words: String) = pumpUntil("\"$words\"") {
        compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()
    }

    /** What the app's toast says (drawn by the shell's host, not by Activity itself). */
    private fun said(words: String) = pumpUntil("the toast \"$words\"") { toasts?.current?.message == words }

    @Test
    fun uploadsThatDidNotFinishAreOneLineWithRetryAllThatOpensToShowEach() {
        val failed = listOf(
            item("a1", "upload_failed", group = "upload_failed", repeat = 3),
            item("a2", "upload_failed", group = "upload_failed")
        )
        showActivity(
            failed + item("a3", "transcript_ready", title = "Transcript ready", read = true),
            listOf(uploadGroup(count = 2, sessions = listOf("s-a1", "s-a2"))),
            groupItems = failed
        )
        await("2 recordings didn't finish uploading")
        // Its items are inside it, not on their own; this phone's failed upload is one of them, so no line of its own.
        assertTrue(compose.onAllNodesWithText("Upload failed — retry").fetchSemanticsNodes().isEmpty())
        assertTrue(compose.onAllNodesWithText("1 recording didn't finish uploading", substring = true).fetchSemanticsNodes().isEmpty())
        compose.onNodeWithText("2 recordings didn't finish uploading").performClick()
        await("Upload failed — retry")
        assertEquals(2, compose.onAllNodesWithText("Upload failed — retry").fetchSemanticsNodes().size)
        await("3 times")
        compose.onNode(hasText("Retry all uploads") and hasClickAction()).performClick()
        said("Trying again. Your other devices try theirs too.")
        assertEquals(1, retried)
    }

    @Test
    fun retryAllOfflineSaysSoAndOneLeftSaysRetry() {
        showActivity(
            listOf(item("a1", "upload_failed", group = "upload_failed")),
            listOf(uploadGroup(count = 1, sessions = listOf("s-a1"))),
            outcome = RetryAllOutcome(requestedAt = null, here = 1, offline = true)
        )
        await("1 recording didn't finish uploading")
        compose.onNode(hasText("Retry") and hasClickAction()).performClick()
        said("Trying again on this phone. You're offline, so your other devices weren't asked.")
    }

    @Test
    fun anUploadThatReachedTheServerReadsUploadedAndTheServersProblemHasItsWords() {
        showActivity(
            listOf(
                item("a1", "upload_failed", resolved = true, read = true, title = "Uploaded"),
                item("a2", "server_problem", title = "Uploads are failing: the server's PHP is missing sodium", session = null)
            ),
            emptyList(),
            language = EchoLanguage.Urdu,
            failed = emptyList()
        )
        await("اپ لوڈ ہو گئی")
        await("سرور پر اپ لوڈز ناکام ہو رہے ہیں")
        // Done, not something to act on: no Retry anywhere.
        assertTrue(compose.onAllNodesWithText("دوبارہ کوشش کریں", substring = true).fetchSemanticsNodes().isEmpty())
        assertNull(compose.onAllNodesWithText("اپ لوڈ ناکام").fetchSemanticsNodes().firstOrNull())
    }

    @Test
    fun aWaitingCallIsCountedHereUntilItsEndReachesTheServer() {
        val none = BadgeDto(count = 0, label = "0", tone = "accent")
        val soon = java.time.Instant.parse("2026-11-26T08:05:00Z")
        val one = BadgeDto(count = 1, label = "1", tone = "accent")
        // Captions opened a session, but the call's end hasn't reached it (offline, held for another account, or just
        // after the call): the server doesn't count it as waiting yet, so this phone does.
        val onItsWay = listOf(rec("w1", "pending_decision", session = "s-w1", endPending = true))
        assertEquals(1, ActivityBadge.bell(none, null, emptyList(), onItsWay, serverReadAt = soon).count)
        // The end is there: the server's number has it (read again then), never counted twice.
        val arrived = listOf(rec("w1", "pending_decision", session = "s-w1"))
        assertEquals(0, ActivityBadge.bell(none, null, emptyList(), arrived, serverReadAt = soon).count)
        assertEquals(1, ActivityBadge.bell(one, null, emptyList(), arrived, serverReadAt = soon).count)
    }

    /** The server counts a call as waiting once it started 4 hours ago, its end there or not: never counted here too. */
    @Test
    fun aCallWhoseEndIsOnItsWayIsLeftToTheServerOnceItStartedFourHoursAgo() {
        val now = java.time.Instant.parse("2026-11-26T12:00:00Z")
        val one = BadgeDto(count = 1, label = "1", tone = "accent")
        val none = BadgeDto(count = 0, label = "0", tone = "accent")
        val recent = listOf(rec("w1", "pending_decision", session = "s-w1", endPending = true, startedAt = "2026-11-26T08:01:00Z"))
        assertEquals(1, ActivityBadge.bell(none, null, emptyList(), recent, serverReadAt = now).count)
        val old = listOf(rec("w1", "pending_decision", session = "s-w1", endPending = true, startedAt = "2026-11-26T07:59:00Z"))
        assertEquals("the server's number has it", 1, ActivityBadge.bell(one, null, emptyList(), old, serverReadAt = now).count)
        // A start written with an offset is the same moment.
        val offset = listOf(rec("w1", "pending_decision", session = "s-w1", endPending = true, startedAt = "2026-11-26T12:59:00+05:00"))
        assertEquals(1, ActivityBadge.bell(one, null, emptyList(), offset, serverReadAt = now).count)
        // With no session on the server it has nothing to count: always counted here.
        val noSession = listOf(rec("w2", "pending_decision", endPending = true, startedAt = "2026-11-26T07:00:00Z"))
        assertEquals(1, ActivityBadge.bell(none, null, emptyList(), noSession, serverReadAt = now).count)
    }

    /** Review of UX-08: the server counts a call only once it started more than 4 hours before: exactly 4 is counted here. */
    @Test
    fun aStartExactlyFourHoursBeforeTheReadIsCountedOnceHere() {
        val read = java.time.Instant.parse("2026-11-26T12:00:00Z")
        val none = BadgeDto(count = 0, label = "0", tone = "accent")
        val one = BadgeDto(count = 1, label = "1", tone = "accent")
        val exactly = listOf(rec("w1", "pending_decision", session = "s-w1", endPending = true, startedAt = "2026-11-26T08:00:00Z"))
        assertEquals(1, ActivityBadge.bell(none, null, emptyList(), exactly, serverReadAt = read).count)
        val justOver = listOf(rec("w1", "pending_decision", session = "s-w1", endPending = true, startedAt = "2026-11-26T07:59:59Z"))
        assertEquals(1, ActivityBadge.bell(one, null, emptyList(), justOver, serverReadAt = read).count)
    }

    /**
     * Review of UX-08: the 4 hours run to when the server's number was read, not to now. A number kept from an hour ago
     * (offline) didn't count a call that turned 4 hours old since, so it is still counted here; with no read time, too.
     */
    @Test
    fun theFourHoursRunToWhenTheServersNumberWasRead() {
        val none = BadgeDto(count = 0, label = "0", tone = "accent")
        val call = listOf(rec("w1", "pending_decision", session = "s-w1", endPending = true, startedAt = "2026-11-26T07:30:00Z"))
        val anHourBefore = java.time.Instant.parse("2026-11-26T11:00:00Z")
        val atNoon = java.time.Instant.parse("2026-11-26T12:00:00Z")
        assertEquals(1, ActivityBadge.bell(none, null, emptyList(), call, serverReadAt = anHourBefore).count)
        assertEquals(1, ActivityBadge.bell(none, null, emptyList(), call, serverReadAt = null).count)
        assertEquals(0, ActivityBadge.bell(none, null, emptyList(), call, serverReadAt = atNoon).count)
    }

    /**
     * Review of UX-08: a call made under another account is never in this account's number, however old: counted here,
     * as Activity lists it. One whose session the server lost (404 to its end) is counted here too.
     */
    @Test
    fun aCallTheServerCanNeverCountIsCountedHereHoweverOld() {
        val read = java.time.Instant.parse("2026-11-26T12:00:00Z")
        val none = BadgeDto(count = 0, label = "0", tone = "accent")
        val me = Owner("https://echoledger.example", "me@example.com")
        val other = Owner("https://echoledger.example", "other@example.com")
        val sixAm = "2026-11-26T06:00:00Z"
        val held = listOf(rec("w1", "pending_decision", session = "s-w1", owner = other, endPending = true, startedAt = sixAm))
        assertEquals(1, ActivityBadge.bell(none, null, emptyList(), held, account = me, serverReadAt = read).count)
        val heldEnded = listOf(rec("w1", "pending_decision", session = "s-w1", owner = other, startedAt = sixAm))
        assertEquals(1, ActivityBadge.bell(none, null, emptyList(), heldEnded, account = me, serverReadAt = read).count)
        // This account's own old call is the server's.
        val mine = listOf(rec("w1", "pending_decision", session = "s-w1", owner = me, endPending = true, startedAt = sixAm))
        val one = BadgeDto(count = 1, label = "1", tone = "accent")
        assertEquals(1, ActivityBadge.bell(one, null, emptyList(), mine, account = me, serverReadAt = read).count)
        val gone = listOf(rec("w1", "pending_decision", session = "s-w1", endPending = true, startedAt = sixAm, sessionGone = true))
        assertEquals(1, ActivityBadge.bell(none, null, emptyList(), gone, account = me, serverReadAt = read).count)
    }

    /** Review of UX-08: the time the number was read is kept with it, and forgotten with it. */
    @Test
    fun theNumbersReadTimeIsKeptWithIt() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/badge", FakeServer.json(200, """{"count": 3, "label": "3", "tone": "accent"}"""))
        val before = java.time.Instant.now()
        vm.refreshBadge()
        pumpUntil("read") { vm.badge.value?.count == 3 }
        val at = vm.badgeReadAt.value
        assertTrue("$at", at != null && !at.isBefore(before))
        // A failed read keeps the number and its time.
        server.on("GET", "/api/badge", FakeServer.json(503, """{"message":"Busy","code":"busy"}"""))
        vm.refreshBadge()
        compose.waitForIdle()
        assertEquals(at, vm.badgeReadAt.value)
        // An older server: neither.
        server.on("GET", "/api/badge", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        vm.refreshBadge()
        pumpUntil("forgotten") { vm.badge.value == null }
        assertEquals(null, vm.badgeReadAt.value)
    }

    @Test
    fun afterKeepOrDiscardTheNumberIsReadAgainWhenTheWorkReachesTheServer() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/badge", FakeServer.json(200, """{"count": 1, "label": "1", "tone": "accent"}"""))
        vm.refreshBadge()
        pumpUntil("read") { vm.badge.value?.count == 1 }
        // Discarded: the server still counts the call until its session is deleted. Its delete runs, and says so.
        server.on("GET", "/api/badge", FakeServer.json(200, """{"count": 0, "label": "0", "tone": "accent"}"""))
        server.on("DELETE", "/api/sessions/s-w1", FakeServer.json(204, ""))
        val future = androidx.work.testing.TestListenableWorkerBuilder<com.echoledger.mobile.net.DiscardWorker>(app)
            .setInputData(androidx.work.workDataOf(com.echoledger.mobile.net.DiscardWorker.KEY_SESSION to "s-w1"))
            .build().startWork()
        pumpUntil("the delete") { future.isDone }
        pumpUntil("read again") { vm.badge.value?.count == 0 }
        // A kept call's upload, or a call's end, asks the same way.
        server.on("GET", "/api/badge", FakeServer.json(200, """{"count": 3, "label": "3", "tone": "accent"}"""))
        com.echoledger.mobile.notify.BadgeRefresh.ask()
        pumpUntil("read once more") { vm.badge.value?.count == 3 }
    }

    @Test
    fun aRetryAllTheServerRefusesIsNotOfflineAndSaysSo() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        val res = app.resources
        for (status in listOf(429, 500)) {
            server.on("POST", "/api/activity/retry-all", FakeServer.json(status, """{"message":"Too many requests.","code":"x"}"""))
            val outcome = settle { vm.retryAll() }
            assertNull(outcome.requestedAt)
            assertFalse("$status is the server's answer, not offline", outcome.offline)
            val words = com.echoledger.mobile.ui.v2.activity.retryAllWords(res, outcome)
            assertTrue(words, words.contains("Couldn't reach your other devices"))
            // Nothing here was sent again: never "Trying again on this phone".
            assertFalse(words, words.contains("on this phone"))
        }
        // Only the connection's own failure is offline.
        assertTrue(com.echoledger.mobile.core.Problems.isOffline(java.io.IOException("Unable to resolve host")))
        assertFalse(com.echoledger.mobile.core.Problems.isOffline(com.echoledger.mobile.net.ApiException(401, "Sign in again.")))
        assertFalse(com.echoledger.mobile.core.Problems.isOffline(com.echoledger.mobile.net.NotPairedException()))
        assertFalse(com.echoledger.mobile.core.Problems.isOffline(java.io.IOException(com.echoledger.mobile.net.UNREADABLE_ANSWER)))
    }

    @Test
    fun aRetryAllPressedHereKeepsItsTimeSoItNeverRunsTwiceHere() {
        File(app.noBackupFilesDir, "retry_all_ran.json").delete()
        runBlocking { app.pairLocally(server) }
        val me = runBlocking { app.graph.settings.current() }.let { Owner.of(it.serverUrl!!, null) }
        runBlocking { app.graph.settings.update { it.copy(account = me) } }
        app.graph.recordings.save(rec("f1", "failed", owner = me))
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        val pressed = "2026-11-26T10:00:00+00:00"
        server.on("POST", "/api/activity/retry-all", FakeServer.json(200, """{"retry_requested_at": "$pressed", "count": 1}"""))
        val outcome = settle { vm.retryAll() }
        assertEquals(pressed, outcome.requestedAt)
        assertEquals(1, outcome.here)
        val words = com.echoledger.mobile.ui.v2.activity.retryAllWords(app.resources, outcome)
        assertEquals("Trying again. Your other devices try theirs too.", words)
        assertFalse("its time is kept as run here", RetryAllRuns.of(app.graph).due(me, pressed))
        // Failed again, then Activity is read with the same press: it isn't run a second time.
        app.graph.recordings.save(rec("f1", "failed", owner = me))
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data": [], "unread_count": 0, "retry_requested_at": "$pressed"}"""))
        settle { vm.activity() }
        compose.waitForIdle()
        assertEquals("failed", app.graph.recordings.get("f1")?.state)
    }

    @Test
    fun onePressReadByEveryoneAtOnceRunsOnce() {
        val runs = RetryAllRuns(File(app.noBackupFilesDir, "retry_all_ran_claim.json").also { it.delete() })
        val ana = Owner.of("https://ledger.example.com", "ana@example.com")
        assertFalse(runs.claim(ana, null))
        val pressed = "2026-11-26T09:00:00+00:00"
        val claimed = java.util.concurrent.atomic.AtomicInteger()
        val threads = List(8) { Thread { if (runs.claim(ana, pressed)) claimed.incrementAndGet() } }
        threads.forEach(Thread::start)
        threads.forEach(Thread::join)
        assertEquals(1, claimed.get())
        assertFalse(runs.due(ana, pressed))
    }

    @Test
    fun theGroupLineSaysWhetherItIsOpenAndRetryAllThatEmptiesItMovesFocusToTheHeading() {
        var groups: List<ActivityGroupDto>? = listOf(uploadGroup(count = 2, sessions = listOf("s-a1", "s-a2")))
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState().also { toasts = it }) {
                    V2ActivityContent(
                        load = { ActivityResponse(listOf(item("w", "transcript_failed", title = "Transcription failed")), 1) },
                        markRead = { 0 },
                        waiting = emptyList(),
                        failedUploads = emptyList(),
                        untranscribed = 0,
                        failedTranscripts = 0,
                        skipped = emptyList(),
                        missed = emptyList(),
                        actions = ActivityActions(onOpenRecording = {}, onFix = {}, onOpenUntranscribed = {}),
                        onKeep = {},
                        onDiscard = {},
                        onRetryUploads = {},
                        onRestore = {},
                        onMissedRead = {},
                        onMissedDismiss = {},
                        today = today,
                        loadGroups = { groups },
                        loadGroup = { emptyList() },
                        onRetryAll = {
                            groups = emptyList()
                            RetryAllOutcome(requestedAt = null, here = 0, offline = false)
                        }
                    )
                }
            }
        }
        await("2 recordings didn't finish uploading")
        fun state(s: String) = SemanticsMatcher("$s") { it.config.getOrNull(SemanticsProperties.StateDescription) == s }
        compose.onNode(state("Collapsed") and hasClickAction()).assertExists()
        compose.onNodeWithText("2 recordings didn't finish uploading").performClick()
        compose.onNode(state("Expanded") and hasClickAction()).assertExists()
        compose.onNode(hasText("Retry all uploads") and hasClickAction()).performClick()
        said("Couldn't reach your other devices. Try again.")
        val focused = SemanticsMatcher("focused") { it.config.getOrNull(SemanticsProperties.Focused) == true }
        pumpUntil("the heading focused") {
            compose.onAllNodes(hasText("Needs action") and focused).fetchSemanticsNodes().isNotEmpty()
        }
    }

    /** With TalkBack on, the move to the heading is said too: input focus alone can leave TalkBack where the line was. */
    @Test
    fun withTalkBackOnRetryAllThatEmptiesTheGroupSaysWhereFocusWent() {
        val a11y = app.getSystemService(android.view.accessibility.AccessibilityManager::class.java)
        org.robolectric.Shadows.shadowOf(a11y).setEnabled(true)
        org.robolectric.Shadows.shadowOf(a11y).setTouchExplorationEnabled(true)
        var groups: List<ActivityGroupDto>? = listOf(uploadGroup(count = 2, sessions = listOf("s-a1", "s-a2")))
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState().also { toasts = it }) {
                    V2ActivityContent(
                        load = { ActivityResponse(listOf(item("w", "transcript_failed", title = "Transcription failed")), 1) },
                        markRead = { 0 },
                        waiting = emptyList(),
                        failedUploads = emptyList(),
                        untranscribed = 0,
                        failedTranscripts = 0,
                        skipped = emptyList(),
                        missed = emptyList(),
                        actions = ActivityActions(onOpenRecording = {}, onFix = {}, onOpenUntranscribed = {}),
                        onKeep = {},
                        onDiscard = {},
                        onRetryUploads = {},
                        onRestore = {},
                        onMissedRead = {},
                        onMissedDismiss = {},
                        today = today,
                        loadGroups = { groups },
                        loadGroup = { emptyList() },
                        onRetryAll = {
                            groups = emptyList()
                            RetryAllOutcome(requestedAt = null, here = 0, offline = false)
                        }
                    )
                }
            }
        }
        await("2 recordings didn't finish uploading")
        compose.onNodeWithText("2 recordings didn't finish uploading").performClick()
        compose.onNode(hasText("Retry all uploads") and hasClickAction()).performClick()
        fun announced() = org.robolectric.Shadows.shadowOf(a11y).sentAccessibilityEvents
            .filter { it.eventType == android.view.accessibility.AccessibilityEvent.TYPE_ANNOUNCEMENT }
            .map { it.text.joinToString("") }
        pumpUntil("the heading said") { "Needs action" in announced() }
    }

    /** Retry all as the two TalkBack tests run it: the group emptied, with [left] still needing the person or not. */
    private fun retryAllEmptiesTheGroup(left: List<ActivityItemDto>) {
        var groups: List<ActivityGroupDto>? = listOf(uploadGroup(count = 2, sessions = listOf("s-a1", "s-a2")))
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState().also { toasts = it }) {
                    V2ActivityContent(
                        load = { ActivityResponse(left, left.size) },
                        markRead = { 0 },
                        waiting = emptyList(),
                        failedUploads = emptyList(),
                        untranscribed = 0,
                        failedTranscripts = 0,
                        skipped = emptyList(),
                        missed = emptyList(),
                        actions = ActivityActions(onOpenRecording = {}, onFix = {}, onOpenUntranscribed = {}),
                        onKeep = {},
                        onDiscard = {},
                        onRetryUploads = {},
                        onRestore = {},
                        onMissedRead = {},
                        onMissedDismiss = {},
                        today = today,
                        loadGroups = { groups },
                        loadGroup = { emptyList() },
                        onRetryAll = {
                            groups = emptyList()
                            RetryAllOutcome(requestedAt = null, here = 0, offline = false)
                        }
                    )
                }
            }
        }
        await("2 recordings didn't finish uploading")
        compose.onNodeWithText("2 recordings didn't finish uploading").performClick()
        compose.onNode(hasText("Retry all uploads") and hasClickAction()).performClick()
        said("Couldn't reach your other devices. Try again.")
    }

    private fun announcements(): List<String> {
        val a11y = app.getSystemService(android.view.accessibility.AccessibilityManager::class.java)
        return org.robolectric.Shadows.shadowOf(a11y).sentAccessibilityEvents
            .filter { it.eventType == android.view.accessibility.AccessibilityEvent.TYPE_ANNOUNCEMENT }
            .map { it.text.joinToString("") }
    }

    /** Review of UX-08: with TalkBack off the heading takes focus, and nothing is said. */
    @Test
    fun withTalkBackOffTheMoveToTheHeadingIsNotSaid() {
        retryAllEmptiesTheGroup(listOf(item("w", "transcript_failed", title = "Transcription failed")))
        val focused = SemanticsMatcher("focused") { it.config.getOrNull(SemanticsProperties.Focused) == true }
        pumpUntil("the heading focused") { compose.onAllNodes(hasText("Needs action") and focused).fetchSemanticsNodes().isNotEmpty() }
        compose.waitForIdle()
        assertEquals(emptyList<String>(), announcements())
    }

    /** Review of UX-08: when nothing else needs the person there is no heading to go to, and TalkBack is told nothing. */
    @Test
    fun withTalkBackOnRetryAllThatLeavesNothingNeededSaysNothing() {
        val a11y = app.getSystemService(android.view.accessibility.AccessibilityManager::class.java)
        org.robolectric.Shadows.shadowOf(a11y).setEnabled(true)
        org.robolectric.Shadows.shadowOf(a11y).setTouchExplorationEnabled(true)
        retryAllEmptiesTheGroup(emptyList())
        pumpUntil("the group gone") { compose.onAllNodesWithText("2 recordings didn't finish uploading").fetchSemanticsNodes().isEmpty() }
        compose.waitForIdle()
        assertTrue("${announcements()}", "Needs action" !in announcements())
    }

    @Test
    fun aRetryAllThatFailsStopsItsSpinnerAndSaysSo() {
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState().also { toasts = it }) {
                    V2ActivityContent(
                        load = { ActivityResponse(emptyList(), 0) },
                        markRead = { 0 },
                        waiting = emptyList(),
                        failedUploads = emptyList(),
                        untranscribed = 0,
                        failedTranscripts = 0,
                        skipped = emptyList(),
                        missed = emptyList(),
                        actions = ActivityActions(onOpenRecording = {}, onFix = {}, onOpenUntranscribed = {}),
                        onKeep = {},
                        onDiscard = {},
                        onRetryUploads = {},
                        onRestore = {},
                        onMissedRead = {},
                        onMissedDismiss = {},
                        today = today,
                        loadGroups = { listOf(uploadGroup(count = 2, sessions = emptyList())) },
                        onRetryAll = { error("broken answer") }
                    )
                }
            }
        }
        await("2 recordings didn't finish uploading")
        compose.onNode(hasText("Retry all uploads") and hasClickAction()).performClick()
        said("Couldn't reach your other devices. Try again.")
        // The button is back (no "Retrying…" left turning).
        await("Retry all uploads")
        assertTrue(compose.onAllNodesWithText("Retrying…").fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun theClassicTabShowsTheSameNumberAndSaysWhenSomethingFailed() {
        val tabs = com.echoledger.mobile.MAIN_TABS.map {
            if (it.key == "activity") it.copy(bell = ActivityBadge.Bell(count = 6, failed = true)) else it
        }
        show {
            com.echoledger.mobile.ui.EchoLedgerTheme {
                com.echoledger.mobile.ui.design.EchoBottomBar(
                    tabs,
                    tabs.first().key,
                    onSelect = {},
                    onReselect = {},
                    recording = false,
                    onRecord = {},
                    onRecordLongPress = {}
                )
            }
        }
        compose.onNode(
            SemanticsMatcher("said") { it.config.getOrNull(SemanticsProperties.StateDescription) == "6 need you, something failed" }
        ).assertExists()
    }
}
