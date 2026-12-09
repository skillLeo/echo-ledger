package com.echoledger.mobile.ui

import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.swipeLeft
import com.echoledger.mobile.core.Activity
import com.echoledger.mobile.data.ActivityItemDto
import com.echoledger.mobile.data.ActivityResponse
import com.echoledger.mobile.data.ActorDto
import com.echoledger.mobile.notify.ActivityWorker
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.settle
import com.echoledger.mobile.testsupport.storeRecording
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The activity centre on the phone (B18): quiet hours, what is new, the API, the list and the settings. */
class ActivityCentreTest : ScreenTest() {
    private fun item(id: String, read: Boolean = false, session: String? = "s-$id") =
        ActivityItemDto(id, "transcript_ready", "Transcript ready", "Call $id", session, read)

    private fun settings() = runBlocking { app.graph.settings.current() }

    @Test
    fun `times and quiet hours are read strictly and wrap past midnight`() {
        assertEquals(1350, Activity.parseHhmm("22:30"))
        listOf("24:00", "7:00", "07:60", "0700", "").forEach { assertNull(it, Activity.parseHhmm(it)) }
        assertTrue(Activity.inQuietHours(true, "22:00", "07:00", 23 * 60))
        assertTrue(Activity.inQuietHours(true, "22:00", "07:00", 6 * 60 + 59))
        assertFalse(Activity.inQuietHours(true, "22:00", "07:00", 7 * 60))
        assertTrue(Activity.inQuietHours(true, "12:00", "13:00", 12 * 60 + 30))
        assertTrue(Activity.inQuietHours(true, "09:00", "09:00", 3 * 60))
        assertFalse(Activity.inQuietHours(false, "22:00", "07:00", 23 * 60))
    }

    @Test
    fun `the first run only learns, later runs show new unread items once, oldest first`() {
        val store = Activity.SeenStore(File(app.noBackupFilesDir, "seen-test.json"))
        assertTrue(store.fresh(listOf(item("old"))).isEmpty())
        val fresh = store.fresh(listOf(item("c"), item("b", read = true), item("a"), item("old")))
        assertEquals(listOf("a", "c"), fresh.map { it.id })
        assertTrue(store.fresh(listOf(item("c"))).isEmpty())
        assertEquals(listOf("EchoLedger" to "4 new notifications"), Activity.notificationText((1..4).map { item("$it") }))
        assertEquals(listOf("Transcript ready" to "Call x"), Activity.notificationText(listOf(item("x"))))
    }

    @Test
    fun `the activity list and read marks go to the server`() {
        runBlocking { app.pairLocally(server) }
        server.on(
            "GET",
            "/api/activity",
            FakeServer.json(
                200,
                """{"data":[{"id":"n1","kind":"device_paired","title":"Pixel paired","body":"x","read":false}],"unread_count":1}"""
            )
        )
        server.on("POST", "/api/activity/read", FakeServer.json(200, """{"unread_count":0}"""))

        assertEquals(1, settle { vm.activity() }!!.unreadCount)
        assertTrue(server.requestsTo("GET", "/api/activity").single().url.query!!.contains("limit=30"))
        assertEquals(0, settle { vm.markActivityRead(listOf("n1")) })
        assertEquals("""{"ids":["n1"]}""", server.requestsTo("POST", "/api/activity/read").single().bodyText())
        assertEquals(0, settle { vm.markActivityRead() })
        assertEquals("{}", server.requestsTo("POST", "/api/activity/read").last().bodyText())
        ActivityWorker.schedule(app) // enqueues without crashing
    }

    private fun problem(id: String) = ActivityItemDto(id, "transcription_failed", "Transcription failed", "Call $id", "s-$id")

    @Test
    fun `an informational item is marked read once seen and never raises the badge`() {
        val opened = mutableListOf<String>()
        val marked = mutableListOf<List<String>?>()
        var unread = -1
        show {
            ActivityScreen(
                load = { ActivityResponse(listOf(item("n2"), item("n1", read = true, session = null)), 1) },
                markRead = {
                    marked += it
                    0
                },
                onOpen = { opened += it },
                onUnread = { unread = it }
            )
        }
        pumpUntil("the list to load") { runCatching { compose.onNodeWithText("Call n2").assertExists() }.isSuccess }
        pumpUntil("the seen item to be marked read") { marked == listOf(listOf("n2")) }
        assertEquals(0, unread)
        compose.onNodeWithText("Call n2").performClick()
        pumpUntil("the recording to open") { opened == listOf("s-n2") }
        assertEquals(listOf(listOf("n2")), marked)
        compose.onNodeWithText("Mark all as read").assertDoesNotExist()
    }

    /** P-043: a row with nowhere to go (a new device: no recording) isn't a button; a recording's row is. */
    @Test
    fun `a row with nowhere to go is not a button, a recording's row is`() {
        show {
            ActivityScreen(
                load = {
                    val device = ActivityItemDto("dev", "device_added", "New device", "Pixel 9 was paired", null)
                    ActivityResponse(listOf(item("rec"), device), 0)
                },
                markRead = { 0 },
                onOpen = {},
                onUnread = {}
            )
        }
        pumpUntil("the list to load") { runCatching { compose.onNodeWithText("Pixel 9 was paired").assertExists() }.isSuccess }
        compose.onNode(hasText("Pixel 9 was paired") and hasClickAction()).assertDoesNotExist()
        compose.onNode(hasText("Call rec") and hasClickAction()).assertExists()
    }

    /**
     * P-043, as D-066 on the desktop and the web's rows: a problem with nowhere to go (no recording) isn't a button either,
     * so while unread it ends with a quiet Mark read; seeing it never clears it. An informational one is read once seen.
     */
    @Test
    fun `a problem with nowhere to go has Mark read until it is read, and seeing it never clears it`() {
        val marked = mutableListOf<List<String>?>()
        var unread = -1
        show {
            ActivityScreen(
                load = {
                    val server = ActivityItemDto("srv", "server_problem", "Uploads are failing", "The server needs a fix", null)
                    val device = ActivityItemDto("dev", "device_added", "New device", "Pixel 9 was paired", null)
                    ActivityResponse(listOf(server, device), 2)
                },
                markRead = {
                    marked += it
                    1
                },
                onOpen = {},
                onUnread = { unread = it }
            )
        }
        pumpUntil("the list to load") { runCatching { compose.onNodeWithText("The server needs a fix").assertExists() }.isSuccess }
        pumpUntil("the seen item to be marked read") { marked == listOf(listOf("dev")) }
        compose.onNode(hasText("The server needs a fix") and hasClickAction()).assertDoesNotExist()
        compose.onAllNodesWithText("Mark read").assertCountEquals(1)
        assertEquals(1, unread)
        compose.onNodeWithText("Mark read").performClick()
        pumpUntil("the problem to be marked read") { marked == listOf(listOf("dev"), listOf("srv")) }
        pumpUntil("Mark read to go") { runCatching { compose.onNodeWithText("Mark read").assertDoesNotExist() }.isSuccess }
        assertEquals(0, unread)
    }

    @Test
    fun `a problem raises the badge until it is opened`() {
        val opened = mutableListOf<String>()
        val marked = mutableListOf<List<String>?>()
        var unread = -1
        show {
            ActivityScreen(
                load = { ActivityResponse(listOf(problem("bad"), item("n1", read = true)), 1) },
                markRead = {
                    marked += it
                    0
                },
                onOpen = { opened += it },
                onUnread = { unread = it }
            )
        }
        pumpUntil("the list to load") { runCatching { compose.onNodeWithText("Call bad").assertExists() }.isSuccess }
        assertEquals(1, unread)
        assertTrue(marked.isEmpty())
        compose.onNodeWithText("Mark all as read").assertExists()
        compose.onNodeWithText("Call bad").performClick()
        pumpUntil("the recording to open") { opened == listOf("s-bad") }
        assertEquals(listOf(listOf("bad")), marked)
        assertEquals(0, unread)
        compose.onNodeWithText("Mark all as read").assertDoesNotExist()
    }

    @Test
    fun `the badge says the number up to 99, then 99+, as the server's label (UX-08)`() {
        assertEquals("9", ActivityBadge.label(9))
        assertEquals("10", ActivityBadge.label(10))
        assertEquals("99", ActivityBadge.label(99))
        assertEquals("99+", ActivityBadge.label(100))
        assertEquals(2, ActivityBadge.needs(listOf(problem("a"), problem("b"), item("c"), problem("d").copy(read = true))))
    }

    @Test
    fun `a swipe dismisses an item, marks it read and takes it off the list`() {
        val marked = mutableListOf<List<String>?>()
        show {
            ActivityScreen(
                load = { ActivityResponse(listOf(problem("n2"), item("n1", read = true)), 1) },
                markRead = {
                    marked += it
                    0
                },
                onOpen = {},
                onUnread = {}
            )
        }
        pumpUntil("the list to load") { runCatching { compose.onNodeWithText("Call n2").assertExists() }.isSuccess }

        compose.onNodeWithText("Call n2").performTouchInput { swipeLeft() }
        pumpUntil("the item to leave") { runCatching { compose.onNodeWithText("Call n2").assertDoesNotExist() }.isSuccess }
        assertEquals(listOf(listOf("n2")), marked)
        compose.onNodeWithText("Call n1").assertExists()
    }

    @Test
    fun `calls waiting for Keep or Discard and problems come first, and an empty list says all is done`() {
        var answer by mutableStateOf(
            ActivityResponse(
                listOf(item("ok"), ActivityItemDto("bad", "transcription_failed", "Transcription failed", "Call bad", "s-bad")),
                1
            )
        )
        var waiting by mutableStateOf(listOf(app.storeRecording(id = "call-1", state = "pending_decision", durationMs = 65_000)))
        var openedWaiting = 0
        var round by mutableStateOf(0)
        show {
            key(round) {
                ActivityScreen(load = {
                    answer
                }, markRead = { 0 }, onOpen = {}, onUnread = {}, waiting = waiting, onOpenWaiting = { openedWaiting++ })
            }
        }
        pumpUntil("the list to load") { runCatching { compose.onNodeWithText("Needs action").assertExists() }.isSuccess }
        compose.onNodeWithText("Review").performClick()
        assertEquals(1, openedWaiting)
        compose.onNodeWithText("Call bad").assertExists()

        answer = ActivityResponse(emptyList(), 0)
        waiting = emptyList()
        round++
        pumpUntil("the empty state") { runCatching { compose.onNodeWithText("You're all caught up").assertExists() }.isSuccess }
    }

    @Test
    fun `notifications and quiet hours are set in Settings`() {
        show { NotificationsSection(vm.settings.collectAsState().value) { vm.updateSettings(it) } }
        compose.onNodeWithContentDescription("Show notifications").performClick()
        pumpUntil("notifications off") { !settings().activityNotifications }
        compose.onNodeWithContentDescription("Quiet hours").performClick()
        pumpUntil("quiet hours on") { settings().quietHours }
        compose.onNodeWithText("From").performTextClearance()
        compose.onNodeWithText("From").performTextInput("23:15")
        pumpUntil("the start to be saved") { settings().quietFrom == "23:15" }
        compose.onNodeWithText("To").performTextClearance()
        compose.onNodeWithText("To").performTextInput("6")
        assertEquals("07:00", settings().quietTo)
    }

    private fun showKinds() = show {
        androidx.compose.foundation.layout.Column(
            androidx.compose.ui.Modifier.verticalScroll(androidx.compose.foundation.rememberScrollState())
        ) { NotificationsSection(vm.settings.collectAsState().value) { vm.updateSettings(it) } }
    }

    @Test
    fun `each kind of notification has its own switch, and Recording has none (Phase 1C B2)`() {
        showKinds()

        compose.onNodeWithContentDescription("Sharing").performScrollTo().performClick()
        pumpUntil("sharing off") { "sharing" in settings().notifyOff }
        compose.onNodeWithContentDescription("Sharing").performScrollTo().performClick()
        pumpUntil("sharing on again") { "sharing" !in settings().notifyOff }
        compose.onNodeWithText("Always on").assertExists()
        compose.onAllNodesWithContentDescription("Recording").assertCountEquals(0)
    }

    @Test
    fun `Test shows one notification of that kind, marked as a test`() {
        org.robolectric.Shadows.shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        com.echoledger.mobile.notify.Notifications.createChannels(app)
        showKinds()

        compose.onNodeWithContentDescription("Test Transcription").performScrollTo().performClick()

        val posted = org.robolectric.Shadows.shadowOf(app.getSystemService(android.app.NotificationManager::class.java)).allNotifications
        val test = posted.single { it.extras.getString("android.title") == "Transcript ready" }
        assertEquals("transcription", test.channelId)
    }

    @Test
    fun `a kind switched off in Android's settings says so, with the way back (Phase 1C B4)`() {
        com.echoledger.mobile.notify.Notifications.createChannels(app)
        val manager = app.getSystemService(android.app.NotificationManager::class.java)
        // As if the person had switched the Uploads channel off in Android's settings.
        manager.deleteNotificationChannel("uploads")
        manager.createNotificationChannel(
            android.app.NotificationChannel("uploads", "Uploads", android.app.NotificationManager.IMPORTANCE_NONE)
        )
        showKinds()

        compose.onNodeWithText("Off in Android's settings, so none of these show.").performScrollTo().assertExists()
        compose.onNodeWithText("Turn on in Android").assertExists()
    }

    @Test
    fun `skipped calls show as one quiet line, and Restore keeps the call`() {
        val skipped = listOf(
            app.storeRecording(id = "s1", state = "skipped", durationMs = 6_000).copy(skippedReason = "too_short"),
            app.storeRecording(id = "s2", state = "skipped", durationMs = 41_000).copy(skippedReason = "not_answered")
        )
        val restored = mutableListOf<String>()
        show {
            ActivityScreen(load = {
                ActivityResponse(emptyList(), 0)
            }, markRead = { 0 }, onOpen = {}, onUnread = {}, skipped = skipped, onRestore = {
                restored +=
                    it
            })
        }

        pumpUntil("the line") { runCatching { compose.onNodeWithText("Skipped 2 short calls").assertExists() }.isSuccess }
        compose.onNodeWithText("Show").performClick()
        compose.onNodeWithText("Not answered", substring = true).assertExists()
        compose.onAllNodesWithText("Restore")[0].performClick()
        assertEquals(1, restored.size)
    }

    @Test
    fun `a shared recording shows its sender in the tile's place, a warning keeps its tile (2_0_0-aa)`() {
        show {
            ActivityScreen(
                load = {
                    ActivityResponse(
                        listOf(
                            ActivityItemDto(
                                "a1",
                                "shared_with_you",
                                "Ayesha Khan sent you a call",
                                "Payment terms",
                                "s-a1",
                                actor = ActorDto(id = 7, name = "Ayesha Khan", avatarColor = 3)
                            ),
                            ActivityItemDto(
                                "a2",
                                "unusual_usage",
                                "Unusual use",
                                "Farah Malik recorded 9 hours",
                                null,
                                actor = ActorDto(id = 8, name = "Farah Malik")
                            )
                        ),
                        0
                    )
                },
                markRead = { 0 },
                onOpen = {},
                onUnread = {}
            )
        }
        pumpUntil("the list to load") { runCatching { compose.onNodeWithText("Payment terms").assertExists() }.isSuccess }
        val looks = compose.onAllNodes(
            androidx.compose.ui.test.hasTestTag(com.echoledger.mobile.ui.v2.activity.ACTOR_AVATAR_TAG),
            useUnmergedTree = true
        ).fetchSemanticsNodes().map { it.config[com.echoledger.mobile.ui.v2.activity.ActorLookKey] }
        assertEquals(listOf(com.echoledger.mobile.ui.v2.activity.ActorLook(picture = false, initials = "AK", colour = 3)), looks)
    }
}
