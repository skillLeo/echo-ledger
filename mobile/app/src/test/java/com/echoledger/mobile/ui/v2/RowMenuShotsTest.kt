package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTouchInput
import com.echoledger.mobile.data.ActivityItemDto
import com.echoledger.mobile.data.ActivityResponse
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.activity.ActivityActions
import com.echoledger.mobile.ui.v2.activity.V2ActivityContent
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.ACTION_TAG
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.util.FixedClockRule
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import java.time.LocalDate
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The row menu on the phone (plans/ROW_MENU.md, flag row_menu_v2) on the narrowest phone (360 dp), light and dark,
 * English and Urdu: the Library's rows with their state (pin, unread, star, up to three label dots, then "+1"), a long
 * press's menu at the finger, the same menu flipped up near the bottom, choosing ("1 selected" with Move, Labels, Export
 * and Trash) and an Activity row's menu. Written to docs/design/screens/phone/row-menu-v2 when recording, otherwise only
 * drawn.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h780dp-xhdpi")
class RowMenuShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/row-menu-v2")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    /** A Saturday afternoon: the rows' "Today", "Yesterday" and weekdays are the same on every day the test runs. */
    @get:Rule
    val clock = FixedClockRule(java.time.Instant.parse("2026-11-21T15:00:00Z"))

    private val variants = listOf(
        false to EchoLanguage.English,
        true to EchoLanguage.English,
        false to EchoLanguage.Urdu,
        true to EchoLanguage.Urdu
    )

    @Before
    fun seed() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        val today = java.time.OffsetDateTime.ofInstant(clock.now, java.time.ZoneOffset.UTC).withHour(9).withMinute(0)
        fun at(daysAgo: Long) = today.minusDays(daysAgo).toString()
        fun marked(row: String, extra: String) = row.replace("\"updated_at\"", "$extra,\"updated_at\"")
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(
                200,
                ServerFixtures.libraryPage(
                    listOf(
                        marked(
                            ServerFixtures.libraryItem("01JA", title = "Bilal Traders", startedAt = at(0)),
                            "\"pinned\":true,\"important\":true,\"opened\":false,\"labels\":[\"Clients\",\"Home\",\"Pay\",\"Family\"]"
                        ),
                        marked(
                            ServerFixtures.libraryItem("01JB", title = "Weekly sync", sourceApp = "zoom", startedAt = at(0)),
                            "\"opened\":true,\"labels\":[\"Clients\"]"
                        ),
                        marked(
                            ServerFixtures.libraryItem("01JC", title = "Shopping list", sourceApp = "voice_note", startedAt = at(1)),
                            "\"opened\":false"
                        ),
                        marked(
                            ServerFixtures.libraryItem("01JD", title = "Rehman Textiles", sourceApp = "phone_call", startedAt = at(2)),
                            "\"opened\":true,\"important\":true"
                        ),
                        marked(
                            ServerFixtures.libraryItem("01JE", title = "Karachi Cargo", sourceApp = "google_meet", startedAt = at(9)),
                            "\"opened\":true"
                        )
                    )
                )
            )
        )
        runBlocking {
            app.graph.library.refresh()
            app.graph.settings.update { it.copy(setupCardHidden = true, recordHintDone = true, avatarTipDone = true) }
        }
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + (UiFlags.ROW_MENU_V2 to true)) }
        pumpUntil("the flag") { vm.settings.value.uiFlags[UiFlags.ROW_MENU_V2] == true }
    }

    private fun has(text: String) = compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun menuIds(): List<String> = compose.onAllNodes(hasClickAction()).fetchSemanticsNodes()
        .mapNotNull { it.config.getOrNull(SemanticsProperties.TestTag)?.takeIf { t -> t.startsWith(ACTION_TAG) }?.removePrefix(ACTION_TAG) }

    private fun longPress(title: String) {
        compose.onNodeWithText(title).performTouchInput { longClick() }
        compose.waitForIdle()
    }

    private fun tapAction(id: String) {
        compose.onAllNodes(SemanticsMatcher.expectValue(SemanticsProperties.TestTag, ACTION_TAG + id) and hasClickAction())
            .onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    /** Draws [name] in each variant: the screen afresh, then [step] (a long press, a pick) on it. */
    private fun each(name: String, ready: String, step: () -> Unit = {}): List<String> {
        val drawn = mutableListOf<String>()
        for ((d, l) in variants) {
            dark = d
            language = l
            round++
            compose.waitForIdle()
            pumpUntil(ready) { has(ready) }
            step()
            compose.waitForIdle()
            val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"
            if (record) captureScreenRoboImage(File(out, "$name-$variant.png").path)
            drawn += variant
        }
        return drawn
    }

    private fun library() = show {
        key(round) {
            EchoV2Theme(darkTheme = dark, language = language) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    Box {
                        V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {}, onOpenAt = { _, _ -> })
                        EchoToastHost(toasts, Modifier.align(Alignment.BottomCenter))
                    }
                }
            }
        }
    }

    @Test
    fun theLibrarysRowsMenuAndChoosing() {
        library()
        val all = listOf("light-en", "dark-en", "light-ur", "dark-ur")
        assertEquals(all, each("rows", "Bilal Traders"))
        assertEquals(
            all,
            each("menu", "Bilal Traders") {
                longPress("Bilal Traders")
                pumpUntil("the menu") { "recording.moveToTrash" in menuIds() }
            }
        )
        assertEquals(
            all,
            each("menu-flipped", "Karachi Cargo") {
                longPress("Karachi Cargo")
                pumpUntil("the menu") { "recording.moveToTrash" in menuIds() }
            }
        )
        assertEquals(
            all,
            each("selecting", "Bilal Traders") {
                longPress("Bilal Traders")
                pumpUntil("the menu") { "recording.select" in menuIds() }
                tapAction("recording.select")
                pumpUntil("choosing") { "recording.select" !in menuIds() && has("1") }
            }
        )
    }

    @Test
    fun anActivityRowsMenu() {
        val items = listOf(
            ActivityItemDto(
                id = "a",
                kind = "upload_failed",
                title = "Upload failed",
                body = "Bilal Traders",
                sessionId = "s-a",
                at = "2026-11-21T09:00:00Z"
            ),
            ActivityItemDto(
                id = "b",
                kind = "transcript_ready",
                title = "Transcript ready",
                body = "Weekly sync",
                read = true,
                at = "2026-11-21T08:00:00Z"
            )
        )
        show {
            key(round) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                        V2ActivityContent(
                            load = { ActivityResponse(items, 1) },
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
                            today = LocalDate.parse("2026-11-21"),
                            rowMenu = true
                        )
                    }
                }
            }
        }
        val all = listOf("light-en", "dark-en", "light-ur", "dark-ur")
        assertEquals(
            all,
            each("activity-menu", "Bilal Traders") {
                // The server writes its titles in English; Urdu shows its own words for the kinds it knows.
                val failed = SemanticsMatcher("the failed upload") { node ->
                    node.config.getOrNull(SemanticsProperties.Text)?.any { it.text == "Bilal Traders" } == true
                }
                compose.onAllNodes(hasClickAction() and failed).onFirst().performTouchInput { longClick() }
                compose.waitForIdle()
                pumpUntil("the menu") { "activity.retry" in menuIds() }
            }
        )
    }
}
