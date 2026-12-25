package com.echoledger.mobile.ui.v2

import android.app.Application
import android.content.res.Configuration
import android.net.Uri
import androidx.activity.ComponentActivity
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.layout.findRootCoordinates
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollToNodeAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.unit.Density
import androidx.work.testing.WorkManagerTestInitHelper
import com.echoledger.mobile.calls.CallPictures
import com.echoledger.mobile.calls.CallShot
import com.echoledger.mobile.calls.CallShots
import com.echoledger.mobile.calls.CallShotsStore
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.testsupport.awaitAppIcons
import com.echoledger.mobile.ui.design.AppIcons
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.RecordingHead
import com.echoledger.mobile.ui.v2.library.TranscriptState
import com.echoledger.mobile.ui.v2.library.V2RecordingContent
import com.echoledger.mobile.ui.v2.library.rememberCallShots
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.util.FixedClockRule
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import java.time.Instant
import org.junit.After
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * MOM-03 on the phone's recording page of a call, in English and Urdu, light and dark, and at the largest text: "2
 * screenshots from this call · Add" under the actions; on a call just ended without photo access, "Took screenshots
 * during this call? · Find them" (asked once), then "· Add screenshots" (the photo picker); Moments' Add screenshots;
 * the review sheet Add opens, each picture ticked (one left out).
 * Written to docs/design/screens/phone/mom-03 when recording.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi", application = Application::class)
class CallShotsShotsTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/mom-03")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var scale by mutableFloatStateOf(1f)
    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private val variants = listOf(
        Triple(false, EchoLanguage.English, 1f),
        Triple(true, EchoLanguage.English, 1f),
        Triple(false, EchoLanguage.Urdu, 1f),
        Triple(true, EchoLanguage.Urdu, 1f),
        Triple(false, EchoLanguage.English, 2f),
        Triple(false, EchoLanguage.Urdu, 2f)
    )

    /** The page shows the call's time of day, and asks only about a call just ended: both against a fixed now. */
    @get:Rule
    val clock = FixedClockRule()

    private val start: Instant = clock.now.minusSeconds(900)

    private val item = LibraryItem(
        id = "01JSESSION",
        clientRef = "rec-local",
        sourceDevice = "phone",
        sourceApp = "whatsapp",
        title = "Bilal Traders · shipment and prices",
        client = NamedRef("01JCLIENT0000000000000000A", "Acme Holdings"),
        startedAt = start.toString(),
        durationMs = 468_000,
        status = "completed",
        transcript = TranscriptSummary(finalStatus = "completed", finalTranscriptId = "01JTRANSCRIPT", finalLanguage = "ur"),
        updatedAt = start.toString()
    )

    private val segments = (0 until 12).map { i ->
        SegmentDto(
            channel = 1 + i % 2,
            speaker = if (i % 2 == 0) "Me" else "Client",
            startMs = 12_000L * i,
            endMs = 12_000L * i + 10_000,
            text = listOf("The invoice is on my screen now.", "Send me a screenshot of it.", "Done, two of them.")[i % 3]
        )
    }

    /** The page watches the job that adds the notification's pictures, as in the app. */
    @Before
    fun workManager() {
        AppIcons.forget()
        WorkManagerTestInitHelper.initializeTestWorkManager(androidx.test.core.app.ApplicationProvider.getApplicationContext())
    }

    @After
    fun reset() {
        CallPictures.ours = CallShots { emptyList() }
        runCatching { WorkManagerTestInitHelper.closeWorkDatabase() }
    }

    private fun page() = compose.setContent {
        val base = LocalContext.current
        val config = LocalConfiguration.current
        val context = remember(scale) { base.createConfigurationContext(Configuration(config).apply { fontScale = scale }) }
        CompositionLocalProvider(LocalDensity provides Density(context), LocalConfiguration provides context.resources.configuration) {
            key(round) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) { Recording() }
                }
            }
        }
    }

    @Composable
    private fun Recording() {
        val shots = rememberCallShots(item, own = true, here = true, allowed = true) {}
        shots?.review?.invoke()
        V2RecordingContent(
            item = item,
            transcript = TranscriptState.Lines(segments),
            positionMs = 0,
            durationMs = 468_000,
            playing = false,
            speed = 1f,
            onPlayPause = {},
            onSeek = {},
            onSpeed = {},
            onShare = {},
            onDelete = {},
            onRetry = {},
            onBack = {},
            onCopy = {},
            onMore = {},
            head = RecordingHead(device = "Galaxy S25 Ultra", callShots = shots?.line, addShots = shots?.add)
        )
    }

    private fun each(name: String, step: () -> Unit = {}) {
        variants.forEach { (d, l, s) ->
            dark = d
            language = l
            scale = s
            round++
            compose.waitForIdle()
            step()
            awaitAppIcons()
            compose.waitForIdle()
            val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}${if (s > 1f) "-200" else ""}"
            if (record) captureScreenRoboImage(File(out, "$name-$variant.png"))
        }
    }

    @Test
    fun screenshotsFromTheCall() {
        CallPictures.ours = CallShots {
            listOf(30_000L, 95_000L).map { CallShot(Uri.parse("file:///shots/$it.png"), start.toEpochMilli() + it, it) }
        }
        page()
        each("found")
    }

    /** A screenshot-like picture: a light page with a few dark lines and a coloured band, saved where the page reads it. */
    private fun picture(name: String, band: Int): Uri {
        val bitmap = android.graphics.Bitmap.createBitmap(270, 585, android.graphics.Bitmap.Config.ARGB_8888)
        val canvas = android.graphics.Canvas(bitmap)
        canvas.drawColor(android.graphics.Color.rgb(245, 245, 242))
        val paint = android.graphics.Paint().apply { color = band }
        canvas.drawRect(0f, 0f, 270f, 70f, paint)
        paint.color = android.graphics.Color.rgb(60, 60, 60)
        (0 until 9).forEach { canvas.drawRect(20f, 110f + it * 48f, 20f + 230f - (it % 3) * 50f, 126f + it * 48f, paint) }
        val file = File(compose.activity.cacheDir, name)
        file.outputStream().use { bitmap.compress(android.graphics.Bitmap.CompressFormat.PNG, 100, it) }
        return Uri.fromFile(file)
    }

    /** Add shows the pictures first, each ticked, one left out here; Add 2 sends the ticked ones. */
    @Test
    fun theReviewSheet() {
        val bands = listOf(
            android.graphics.Color.rgb(18, 140, 126),
            android.graphics.Color.rgb(37, 99, 235),
            android.graphics.Color.rgb(217, 119, 6)
        )
        val shots = listOf(30_000L, 95_000L, 152_000L).mapIndexed { i, at ->
            CallShot(picture("review-$i.png", bands[i]), start.toEpochMilli() + at, at)
        }
        CallPictures.ours = CallShots { shots }
        page()
        each("review") {
            val add = if (language == EchoLanguage.Urdu) "شامل کریں" else "Add"
            // Each round draws the page afresh and reads the call's pictures off the main thread, so its Add comes a moment later.
            compose.waitUntil(5_000) { compose.onAllNodes(hasText(add) and hasClickAction()).fetchSemanticsNodes().isNotEmpty() }
            compose.onAllNodes(hasText(add) and hasClickAction()).onFirst().performClick()
            compose.waitForIdle()
            val second = if (language == EchoLanguage.Urdu) "1:35 پر اسکرین شاٹ" else "Screenshot at 1:35"
            compose.onNodeWithContentDescription(second).performClick()
            // The thumbnails are read off the main thread.
            repeat(5) {
                Thread.sleep(100)
                compose.waitForIdle()
            }
            // Nothing runs to the screen's edge: the pictures keep the page's margin, in either direction.
            listOf("0:30", "1:35", "2:32").forEach { at ->
                keepsTheMargin(if (language == EchoLanguage.Urdu) "$at پر اسکرین شاٹ" else "Screenshot at $at")
            }
        }
    }

    private fun keepsTheMargin(description: String) {
        val node = compose.onNodeWithContentDescription(description).fetchSemanticsNode()
        val box = node.boundsInRoot
        val width = node.layoutInfo.coordinates.findRootCoordinates().size.width
        val margin = with(compose.density) { EchoTokens.Layout.pagePaddingMobile.toPx() } - 1f
        assertTrue("$description starts ${box.left} px from the edge", box.left >= margin)
        assertTrue("$description ends ${width - box.right} px from the edge", width - box.right >= margin)
    }

    @Test
    fun aCallJustEndedAsksOnce() {
        page()
        each("ask")
    }

    @Test
    fun withoutPhotoAccessThePicker() {
        CallShotsStore.markAsked(compose.activity)
        page()
        each("picker")
    }

    @Test
    fun momentsAddScreenshots() {
        page()
        each("moments") {
            val tab = if (language == EchoLanguage.Urdu) "لمحات" else "Moments"
            // At the largest text the page's head fills the screen: the tabs are a scroll away.
            compose.onAllNodes(hasScrollToNodeAction()).onFirst().performScrollToNode(hasText(tab) and hasClickAction())
            compose.onAllNodes(hasText(tab) and hasClickAction()).onFirst().performClick()
        }
    }
}
