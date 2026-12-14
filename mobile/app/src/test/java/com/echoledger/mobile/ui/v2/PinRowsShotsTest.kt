package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performTouchInput
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.ACTION_TAG
import com.echoledger.mobile.ui.v2.library.ActionIconKey
import com.echoledger.mobile.ui.v2.library.PhoneAction
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * PIN-01 on the Library, in English and Urdu, light and dark: an important row's star beside its length
 * (after-library-star-*.png), and a pinned row held part way through its swipe, whose back offers Unpin with the
 * crossed-out pin (after-row-swipe-*.png), and a row held toward the trash (after-row-swipe-trash-*.png). Written
 * to docs/design/screens/phone/pin-01 when recording, otherwise only drawn. A memory line's Unpin is in
 * docs/v2/gate3/phone/app/workspace-memory-*.png (WorkspaceTest).
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi")
class PinRowsShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/pin-01")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private fun row(id: String, title: String, app: String, extra: String, startedAt: String) =
        ServerFixtures.libraryItem(id, title = title, sourceApp = app, startedAt = startedAt)
            .replace("\"updated_at\"", "$extra,\"updated_at\"")

    @Before
    fun seed() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        val today = java.time.OffsetDateTime.now().withHour(9).withMinute(0).withSecond(0).withNano(0)
        fun at(daysAgo: Long) = today.minusDays(daysAgo).toString()
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(
                200,
                ServerFixtures.libraryPage(
                    listOf(
                        row("01JA", "Bilal Traders", "whatsapp", "\"opened\":true,\"important\":true", at(0)),
                        row("01JB", "Weekly sync", "zoom", "\"opened\":true", at(1)),
                        row("01JE", "Karachi Cargo", "google_meet", "\"opened\":true,\"pinned\":true", at(9))
                    )
                )
            )
        )
        server.on("GET", "/api/search.*", FakeServer.json(200, """{"data":[]}"""))
        runBlocking { app.graph.library.refresh() }
    }

    private fun draw() = show {
        key(round) {
            EchoV2Theme(darkTheme = dark, language = language) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    Box {
                        V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {})
                        EchoToastHost(toasts)
                    }
                }
            }
        }
    }

    private fun showing(d: Boolean, l: EchoLanguage): String {
        dark = d
        language = l
        round++
        compose.waitForIdle()
        compose.waitUntil(5_000) { compose.onAllNodesWithText("Karachi Cargo", substring = true).fetchSemanticsNodes().isNotEmpty() }
        return "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"
    }

    private val variants = listOf(
        false to EchoLanguage.English,
        true to EchoLanguage.English,
        false to EchoLanguage.Urdu,
        true to EchoLanguage.Urdu
    )

    @Test
    fun anImportantRowsStar() {
        draw()
        val drawn = variants.map { (d, l) ->
            showing(d, l).also { if (record) captureScreenRoboImage(File(out, "after-library-star-$it.png").path) }
        }
        assertEquals(listOf("light-en", "dark-en", "light-ur", "dark-ur"), drawn)
    }

    /**
     * The pinned row held half way toward its end (the left edge in English, the right in Urdu): its back offers
     * Unpin with the crossed-out pin, its words whole. One variant a test, so the held finger never has to let go (which
     * would unpin).
     */
    private fun heldSwipe(d: Boolean, l: EchoLanguage) {
        draw()
        val variant = showing(d, l)
        compose.onNodeWithText("Karachi Cargo", substring = true).performTouchInput {
            val rtl = l == EchoLanguage.Urdu
            down(if (rtl) centerRight - Offset(width * 0.1f, 0f) else centerLeft + Offset(width * 0.1f, 0f))
            moveBy(Offset(if (rtl) -width * 0.5f else width * 0.5f, 0f))
        }
        compose.waitForIdle()
        compose.onNode(SemanticsMatcher.expectValue(ActionIconKey, EchoIcons.Unpin.name)).assertExists()
        if (record) captureScreenRoboImage(File(out, "after-row-swipe-$variant.png").path)
    }

    /**
     * A row held half way toward its start (the right edge in English, the left in Urdu): its back offers Move to trash
     * with the bin, in actions.json's words, whole (after-row-swipe-trash-*.png).
     */
    private fun heldTrashSwipe(d: Boolean, l: EchoLanguage) {
        draw()
        val variant = showing(d, l)
        compose.onNodeWithText("Karachi Cargo", substring = true).performTouchInput {
            val rtl = l == EchoLanguage.Urdu
            down(if (rtl) centerLeft + Offset(width * 0.1f, 0f) else centerRight - Offset(width * 0.1f, 0f))
            moveBy(Offset(if (rtl) width * 0.5f else -width * 0.5f, 0f))
        }
        compose.waitForIdle()
        // Every row has its back; the one held shows the bin, named as actions.json's Move to trash.
        val row = compose.onNode(hasText("Karachi Cargo", substring = true) and hasClickAction()).fetchSemanticsNode().boundsInRoot
        fun onRow(nodes: List<SemanticsNode>) = nodes.any { it.boundsInRoot.center.y in row.top..row.bottom }
        assertTrue(onRow(compose.onAllNodes(SemanticsMatcher.expectValue(ActionIconKey, EchoIcons.Delete.name)).fetchSemanticsNodes()))
        assertTrue(onRow(compose.onAllNodesWithTag(ACTION_TAG + PhoneAction.SwipeToTrash.id, useUnmergedTree = true).fetchSemanticsNodes()))
        if (record) captureScreenRoboImage(File(out, "after-row-swipe-trash-$variant.png").path)
    }

    @Test
    fun aRowsTrashSwipeLightEnglish() = heldTrashSwipe(false, EchoLanguage.English)

    @Test
    fun aRowsTrashSwipeDarkEnglish() = heldTrashSwipe(true, EchoLanguage.English)

    @Test
    fun aRowsTrashSwipeLightUrdu() = heldTrashSwipe(false, EchoLanguage.Urdu)

    @Test
    fun aRowsTrashSwipeDarkUrdu() = heldTrashSwipe(true, EchoLanguage.Urdu)

    @Test
    fun aPinnedRowsSwipeLightEnglish() = heldSwipe(false, EchoLanguage.English)

    @Test
    fun aPinnedRowsSwipeDarkEnglish() = heldSwipe(true, EchoLanguage.English)

    @Test
    fun aPinnedRowsSwipeLightUrdu() = heldSwipe(false, EchoLanguage.Urdu)

    @Test
    fun aPinnedRowsSwipeDarkUrdu() = heldSwipe(true, EchoLanguage.Urdu)
}
