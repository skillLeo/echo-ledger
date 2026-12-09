package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.data.ActivityGroupDto
import com.echoledger.mobile.data.ActivityItemDto
import com.echoledger.mobile.data.ActivityResponse
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.ActivityBadge
import com.echoledger.mobile.ui.v2.activity.ActivityActions
import com.echoledger.mobile.ui.v2.activity.RetryAllOutcome
import com.echoledger.mobile.ui.v2.activity.V2ActivityContent
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.ActivityBell
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import java.time.LocalDate
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * UX-08 on the phone in English and Urdu, light and dark, at the phone's text size and the largest: Activity with the
 * uploads that didn't finish as one line with Retry all (closed and opened), an upload that went up after all
 * ("Uploaded"), the server's own problem and a repeated item ("2 times"); and the bell with Activity's number, in the
 * accent and, when something failed, red. Written to docs/design/screens/phone/ux-08 when recording (after-*.png); the
 * before-*.png there were drawn on f8397ac7, where each failure was its own row and the bell always red.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h780dp-xhdpi")
class ActivityUx08ShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/ux-08")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private companion object {
        const val SERVER_TITLE = "Uploads are failing: the server's PHP is missing sodium"
        const val GROUP_EN = "3 recordings didn't finish uploading"
        const val GROUP_UR = "3 ریکارڈنگز اپ لوڈ نہیں ہو سکیں"
    }

    private var scale by mutableFloatStateOf(1f)
    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)
    private var groupReads = 0

    private val variants = listOf(
        Triple(false, EchoLanguage.English, 1f),
        Triple(true, EchoLanguage.English, 1f),
        Triple(false, EchoLanguage.Urdu, 1f),
        Triple(true, EchoLanguage.Urdu, 1f),
        Triple(false, EchoLanguage.English, 2f),
        Triple(false, EchoLanguage.Urdu, 2f)
    )

    private fun item(id: String, kind: String, title: String, body: String, at: String, read: Boolean = false) =
        ActivityItemDto(id = id, kind = kind, title = title, body = body, sessionId = "s-$id", read = read, at = at)

    private fun upload(id: String, body: String, at: String) =
        item(id, "upload_failed", "Upload failed — retry", body, at).copy(group = "upload_failed")

    private val failed = listOf(
        upload("u1", "Bilal Traders", "2026-11-26T09:10:00Z").copy(repeatCount = 3),
        upload("u2", "Rehman and Sons Textiles", "2026-11-26T08:40:00Z"),
        upload("u3", "Weekly sync", "2026-11-26T08:05:00Z")
    )

    private val items = failed + listOf(
        item("p1", "server_problem", SERVER_TITLE, "sudo apt install php8.3-sodium", "2026-11-26T07:30:00Z").copy(sessionId = null),
        item("t1", "transcript_failed", "Transcription failed", "Call with Omar", "2026-11-26T07:00:00Z").copy(repeatCount = 2),
        item("d1", "upload_failed", "Uploaded", "Voice note", "2026-11-26T06:00:00Z", read = true).copy(resolved = true),
        item("r1", "transcript_ready", "Transcript ready", "Acme Holdings", "2026-11-25T16:00:00Z", read = true)
    )

    private val groups = listOf(
        ActivityGroupDto(group = "upload_failed", count = 3, unread = 3, sessionIds = failed.mapNotNull { it.sessionId }, at = failed[0].at)
    )

    private fun variantName(d: Boolean, l: EchoLanguage, s: Float) =
        "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}${if (s > 1f) "-200" else ""}"

    private fun scaled(content: @androidx.compose.runtime.Composable () -> Unit) = show {
        val density = LocalDensity.current
        CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale = scale)) {
            key(round) { EchoV2Theme(darkTheme = dark, language = language) { content() } }
        }
    }

    @Test
    fun activityWithTheUploadGroup() {
        scaled {
            CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                V2ActivityContent(
                    load = { ActivityResponse(items, items.count { !it.read }) },
                    markRead = { 0 },
                    waiting = emptyList(),
                    failedUploads = listOf("local-1"),
                    failedSessions = setOf("s-u1"),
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
                    today = LocalDate.parse("2026-11-26"),
                    loadGroups = { groups },
                    loadGroup = {
                        groupReads++
                        failed
                    },
                    onRetryAll = { RetryAllOutcome(requestedAt = "2026-11-26T10:00:00+00:00", here = 1, offline = false) }
                )
            }
        }
        variants.forEach { (d, l, s) ->
            dark = d
            language = l
            scale = s
            round++
            val line = if (l == EchoLanguage.Urdu) GROUP_UR else GROUP_EN
            pumpUntil("the group line") { compose.onAllNodesWithText(line).fetchSemanticsNodes().isNotEmpty() }
            if (record) compose.onRoot().captureRoboImage(File(out, "after-activity-${variantName(d, l, s)}.png").path)
            val reads = groupReads
            compose.onNodeWithText(line, useUnmergedTree = true).performClick()
            // Its items are read when it opens (at the largest text they may be below the fold).
            pumpUntil("opened") { groupReads > reads }
            compose.waitForIdle()
            if (record) compose.onRoot().captureRoboImage(File(out, "after-activity-open-${variantName(d, l, s)}.png").path)
            compose.onNodeWithText(line, useUnmergedTree = true).performClick()
        }
    }

    @Test
    fun theBellInTheAccentAndRedWhenSomethingFailed() {
        scaled {
            Row(
                Modifier.background(EchoV2.colors.bgCanvas).padding(16.dp),
                horizontalArrangement = Arrangement.spacedBy(24.dp)
            ) {
                ActivityBell(ActivityBadge.Bell(count = 6, failed = false)) {}
                ActivityBell(ActivityBadge.Bell(count = 6, failed = true)) {}
                ActivityBell(ActivityBadge.Bell(count = 120, failed = false)) {}
            }
        }
        variants.forEach { (d, l, s) ->
            dark = d
            language = l
            scale = s
            round++
            compose.waitForIdle()
            if (record) compose.onRoot().captureRoboImage(File(out, "after-bell-${variantName(d, l, s)}.png").path)
        }
    }
}
