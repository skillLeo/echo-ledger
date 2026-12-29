package com.echoledger.mobile.ui.v2

import android.Manifest
import android.graphics.Bitmap
import android.graphics.Color
import android.net.Uri
import androidx.activity.compose.LocalActivityResultRegistryOwner
import androidx.activity.result.ActivityResultRegistry
import androidx.activity.result.ActivityResultRegistryOwner
import androidx.activity.result.contract.ActivityResultContract
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.performClick
import androidx.core.app.ActivityOptionsCompat
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleOwner
import androidx.lifecycle.LifecycleRegistry
import androidx.lifecycle.compose.LocalLifecycleOwner
import com.echoledger.mobile.calls.CallPictures
import com.echoledger.mobile.calls.CallShot
import com.echoledger.mobile.calls.CallShots
import com.echoledger.mobile.calls.CallShotsStore
import com.echoledger.mobile.calls.SystemScreenshots
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.awaitJobOver
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.CallShotsLine
import com.echoledger.mobile.ui.v2.library.CallShotsReviewBody
import com.echoledger.mobile.ui.v2.library.CallShotsReviewFor
import com.echoledger.mobile.ui.v2.library.callShotsLine
import com.echoledger.mobile.ui.v2.library.recordedHere
import com.echoledger.mobile.ui.v2.library.rememberCallShots
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.io.ByteArrayOutputStream
import java.io.File
import java.time.Instant
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.GraphicsMode

/**
 * MOM-03 on a call's recording page: "2 screenshots from this call · Add" shows them, each ticked, and sends the ticked
 * ones to Moments at their times; on a call that has just ended without access, "Took screenshots during this call? ·
 * Find them" asks for photo access, once; without it, Add screenshots opens the photo picker. × puts the line away on
 * that recording. Old calls are never asked about; only calls recorded on this phone have the line or the button.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class CallShotsLineTest : ScreenTest() {
    private val session = "01JSESSIONCALLSHOTS0000000"
    private val start = Instant.now().minusSeconds(600).toEpochMilli()
    private var reloaded = 0
    private val launched = mutableListOf<Any?>()
    private var grant: String? = null
    private var picked: List<Uri> = emptyList()

    private fun item(startMs: Long = start, sourceApp: String = "whatsapp") = LibraryItem(
        id = session,
        clientRef = "rec-local",
        sourceApp = sourceApp,
        title = "Bilal Traders",
        startedAt = Instant.ofEpochMilli(startMs).toString(),
        durationMs = 158_000,
        status = "completed",
        updatedAt = Instant.ofEpochMilli(startMs).toString()
    )

    /** The page's lifecycle, so going away to Android's settings and coming back can be played. */
    private val owner = object : LifecycleOwner {
        val registry = LifecycleRegistry(this).apply { currentState = Lifecycle.State.RESUMED }
        override val lifecycle: Lifecycle get() = registry
    }

    private val results = object : ActivityResultRegistryOwner {
        override val activityResultRegistry = object : ActivityResultRegistry() {
            override fun <I : Any?, O : Any?> onLaunch(
                requestCode: Int,
                contract: ActivityResultContract<I, O>,
                input: I,
                options: ActivityOptionsCompat?
            ) {
                launched += input
                when (contract) {
                    is ActivityResultContracts.RequestMultiplePermissions -> {
                        grant?.let { shadowOf(app).grantPermissions(it) }
                        dispatchResult(requestCode, (input as Array<*>).associate { it to (it == grant) })
                    }

                    else -> dispatchResult(requestCode, picked)
                }
            }
        }
    }

    @Before
    fun serve() {
        runBlocking { app.pairLocally(server) }
        var n = 0
        server.on("POST", "/api/sessions/$session/screens") {
            n++
            FakeServer.json(201, """{"data":{"id":"01JSCREEN$n","index":$n,"at_ms":0,"width":2,"height":2,"trigger":"manual"}}""")
        }
    }

    @After
    fun reset() {
        CallPictures.ours = CallShots { emptyList() }
        CallPictures.screenshots = SystemScreenshots::taken
    }

    private fun png(name: String): Uri {
        val picture = Bitmap.createBitmap(30, 20, Bitmap.Config.ARGB_8888).apply { eraseColor(Color.rgb(200, 80, 40)) }
        val bytes = ByteArrayOutputStream().also { picture.compress(Bitmap.CompressFormat.PNG, 100, it) }.toByteArray()
        return Uri.fromFile(File(app.cacheDir, name).apply { writeBytes(bytes) })
    }

    private fun page(item: LibraryItem = item(), language: EchoLanguage = EchoLanguage.English, here: Boolean = true) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            val toasts = rememberEchoToastState()
            CompositionLocalProvider(
                LocalEchoToasts provides toasts,
                LocalActivityResultRegistryOwner provides results,
                LocalLifecycleOwner provides owner
            ) {
                Box {
                    Column {
                        val ui = rememberCallShots(item, own = true, here = here, allowed = true) { reloaded++ }
                        ui?.line?.invoke()
                        ui?.add?.invoke()
                        ui?.review?.invoke()
                    }
                    EchoToastHost(toasts, Modifier.align(Alignment.BottomCenter))
                }
            }
        }
    }

    private fun has(words: String) = compose.onAllNodes(hasText(words, substring = true)).fetchSemanticsNodes().isNotEmpty()

    private fun await(words: String) = pumpUntil("\"$words\"") { has(words) }

    private fun tap(words: String) {
        compose.onAllNodes(hasText(words)).fetchSemanticsNodes().let { assertTrue("\"$words\" shows", it.isNotEmpty()) }
        compose.onNode(hasText(words) and androidx.compose.ui.test.hasClickAction()).performClick()
        compose.waitForIdle()
    }

    private fun sent() = server.requestsTo("POST", "/api/sessions/$session/screens")

    @Test
    fun whichLineShows() {
        val none = SystemScreenshots.Access.NONE

        // found, access, may ask, asked, put away, a call, just ended
        fun line(found: Int, access: SystemScreenshots.Access, flags: String) =
            callShotsLine(found, access, 'k' in flags, 'a' in flags, 'p' in flags, 'c' in flags, 'r' in flags)
        assertEquals(CallShotsLine.Found, line(2, none, "kc"))
        assertEquals(CallShotsLine.Ask, line(0, none, "kcr"))
        assertEquals("asked once, never again", CallShotsLine.Pick, line(0, none, "kacr"))
        assertEquals("the Play build: the picker", CallShotsLine.Pick, line(0, none, "cr"))
        assertEquals("looked, nothing there", CallShotsLine.None, line(0, SystemScreenshots.Access.FULL, "kacr"))
        assertEquals("only the photos picked: the picker for more", CallShotsLine.Pick, line(0, SystemScreenshots.Access.PARTIAL, "kacr"))
        assertEquals("an old call", CallShotsLine.None, line(0, none, "kc"))
        assertEquals("a voice note", CallShotsLine.None, line(0, none, "kr"))
        assertEquals("put away", CallShotsLine.None, line(2, none, "kpcr"))
    }

    /**
     * Add shows the pictures before any goes, each ticked; one unticked stays on the phone, and only the
     * ticked ones go to Moments at their times.
     */
    @Test
    fun addShowsThePicturesFirstAndSendsOnlyTheTickedOnes() {
        val shots = listOf(CallShot(png("a.png"), start + 12_000, 12_000), CallShot(png("b.png"), start + 95_000, 95_000))
        CallPictures.ours = CallShots { id -> if (id == "rec-local") shots else emptyList() }
        page()
        await("2 screenshots from this call")
        tap("Add")
        await("Screenshots from this call")
        await("Add 2 screenshots")
        assertEquals("nothing goes before the person says so", 0, sent().size)
        compose.onNodeWithContentDescription("Screenshot at 1:35").performClick()
        compose.onNode(hasText("Add 1 screenshot") and androidx.compose.ui.test.hasClickAction()).performClick()
        pumpUntil("sent") { sent().size == 1 }
        await("Added 1 screenshot to Moments")
        assertEquals("Moments reads the screens again", 1, reloaded)
        assertEquals("only the ticked one", setOf(shots[0].uri.toString()), CallShotsStore.added(app, session))
        await("1 screenshot from this call")
        assertEquals("no photo access was asked for", emptyList<Any?>(), launched)
    }

    /** Moments' Add screenshots shows the pictures found first too; closing the sheet sends nothing. */
    @Test
    fun momentsAddScreenshotsShowsThePicturesFoundFirst() {
        CallPictures.ours = CallShots { listOf(CallShot(png("c.png"), start + 3_000, 3_000)) }
        page()
        await("1 screenshot from this call")
        tap("Add screenshots")
        await("Add 1 screenshot")
        compose.onNodeWithContentDescription("Screenshot at 0:03").assertExists()
        assertEquals("not the picker: the pictures found", emptyList<Any?>(), launched)
        compose.onNodeWithContentDescription("Close").performClick()
        pumpUntil("closed") { !has("Add 1 screenshot") }
        assertEquals("closed: nothing sent", 0, sent().size)
    }

    /** The after-call notification's Add opens the call's pictures to pick from; none go by itself. */
    @Test
    fun theNotificationsAddShowsThePicturesToPickAndKeepsOnlyThoseTicked() {
        app.storeRecording(
            id = "call-n",
            state = "pending_decision",
            sourceApp = "whatsapp",
            startedAt = Instant.ofEpochMilli(start).toString(),
            durationMs = 60_000
        )
        val first = png("n1.png")
        val second = png("n2.png")
        CallPictures.ours = CallShots { id ->
            if (id == "call-n") listOf(CallShot(first, start + 3_000, 3_000), CallShot(second, start + 9_000, 9_000)) else emptyList()
        }
        var done = false
        show { EchoV2Theme(darkTheme = false, language = EchoLanguage.English) { CallShotsReviewFor("call-n") { done = true } } }
        await("Add 2 screenshots")
        assertNull("nothing is added until Add", CallShotsStore.wanted(app, "call-n"))
        compose.onNodeWithContentDescription("Screenshot at 0:09").performClick()
        tap("Add 1 screenshot")
        pumpUntil("kept for the call") { CallShotsStore.wanted(app, "call-n") != null }
        assertEquals(listOf(first.toString()), CallShotsStore.wanted(app, "call-n")!!.shots.map { it.uri.toString() })
        pumpUntil("the sheet closed") { done }
    }

    /** A picture left out stays out when the screen is made again (rotation, dark mode, text size): Add 1 stays Add 1. */
    @Test
    fun aPictureLeftOutStaysOutWhenTheScreenIsMadeAgain() {
        val shots = listOf(CallShot(png("k1.png"), start + 3_000, 3_000), CallShot(png("k2.png"), start + 9_000, 9_000))
        val again = androidx.compose.ui.test.junit4.StateRestorationTester(compose)
        again.setContent { EchoV2Theme(darkTheme = false, language = EchoLanguage.English) { CallShotsReviewBody(shots) {} } }
        await("Add 2 screenshots")
        compose.onNodeWithContentDescription("Screenshot at 0:09").performClick()
        await("Add 1 screenshot")
        again.emulateSavedInstanceStateRestore()
        await("Add 1 screenshot")
        assertTrue("the picture left out did not come back ticked", !has("Add 2 screenshots"))
    }

    /** A call whose pictures are all gone (or added already): the notification's Add says so, not nothing. */
    @Test
    fun theNotificationsAddSaysSoWhenThereIsNothingToPick() {
        app.storeRecording(
            id = "call-none",
            state = "pending_decision",
            startedAt = Instant.ofEpochMilli(start).toString(),
            durationMs = 60_000
        )
        CallPictures.ours = CallShots { emptyList() }
        show { EchoV2Theme(darkTheme = false, language = EchoLanguage.English) { CallShotsReviewFor("call-none") {} } }
        await("No screenshots from this call")
    }

    /** The notification's pictures go in the background: once they have, an open page reads its screens again. */
    @Test
    fun anOpenPageReadsItsScreensAgainOnceTheNotificationsPicturesHaveGone() {
        page()
        compose.waitForIdle()
        val before = reloaded
        com.echoledger.mobile.calls.AddScreenshotsWorker.enqueue(app, "rec-local", session)
        val work = androidx.work.WorkManager.getInstance(app)
            .getWorkInfosForUniqueWork(com.echoledger.mobile.calls.AddScreenshotsWorker.workName("rec-local")).get().single()
        androidx.work.testing.WorkManagerTestInitHelper.getTestDriver(app)!!.setAllConstraintsMet(work.id)
        pumpUntil("the page read its screens again") { reloaded > before }
        awaitJobOver(work.id)
    }

    /** Only a call recorded on this phone, never a voice note, an import or another device's recording. */
    @Test
    fun onlyACallRecordedOnThisPhoneHasTheLineOrTheButton() {
        val phone = com.echoledger.mobile.data.NamedRef("dev-phone", "Pixel 9")
        val desktop = com.echoledger.mobile.data.NamedRef("dev-mac", "MacBook")
        assertTrue(recordedHere(item().copy(device = phone), "dev-phone"))
        assertTrue("another device's call", !recordedHere(item().copy(device = desktop), "dev-phone"))
        assertTrue("a voice note (and an import)", !recordedHere(item(sourceApp = "voice_note").copy(device = phone), "dev-phone"))
        assertTrue("a call app the person added (Other)", recordedHere(item(sourceApp = "other").copy(device = phone), "dev-phone"))
        assertTrue("no device", !recordedHere(item(), "dev-phone"))
        assertTrue("not signed in", !recordedHere(item().copy(device = phone), null))
        CallPictures.ours = CallShots { listOf(CallShot(png("d.png"), start + 3_000, 3_000)) }
        page(here = false)
        compose.waitForIdle()
        assertTrue(!has("screenshot"))
        assertTrue(!has("Add screenshots"))
        assertTrue(!has("Took screenshots during this call?"))
    }

    @Test
    fun onACallJustEndedFindThemAsksForPhotoAccessOnce() {
        CallPictures.screenshots = { _, _ -> listOf(Uri.parse("file:///Screenshots/s.png") to start + 40_000) }
        grant = Manifest.permission.READ_MEDIA_IMAGES
        page()
        await("Took screenshots during this call?")
        tap("Find them")
        assertEquals(
            listOf(Manifest.permission.READ_MEDIA_IMAGES, Manifest.permission.READ_MEDIA_VISUAL_USER_SELECTED),
            (launched.single() as Array<*>).toList()
        )
        await("1 screenshot from this call")
        assertTrue(CallShotsStore.asked(app))
    }

    @Test
    fun withoutPhotoAccessAddScreenshotsOpensThePhotoPicker() {
        grant = null
        page()
        tap("Find them")
        await("Add screenshots")
        picked = listOf(png("picked.png"))
        compose.onAllNodes(hasText("Add screenshots") and androidx.compose.ui.test.hasClickAction()).fetchSemanticsNodes().size.let {
            assertEquals("on the line and in Moments", 2, it)
        }
        compose.onAllNodes(hasText("Add screenshots") and androidx.compose.ui.test.hasClickAction())[0].performClick()
        pumpUntil("sent") { sent().size == 1 }
        val request = launched.last() as androidx.activity.result.PickVisualMediaRequest
        assertEquals("the picker, pictures only", ActivityResultContracts.PickVisualMedia.ImageOnly, request.mediaType)
        assertTrue("access was refused: nothing said about finding none", !has("No screenshots from this call"))
        await("Added 1 screenshot to Moments")
    }

    /** Photo access given in Android's settings counts once the page is back, without asking again. */
    @Test
    fun photoAccessGivenInSettingsCountsWhenThePageIsBack() {
        CallPictures.screenshots = { _, _ -> listOf(Uri.parse("file:///Screenshots/s.png") to start + 40_000) }
        page()
        await("Took screenshots during this call?")
        owner.registry.handleLifecycleEvent(Lifecycle.Event.ON_PAUSE)
        shadowOf(app).grantPermissions(Manifest.permission.READ_MEDIA_IMAGES)
        owner.registry.handleLifecycleEvent(Lifecycle.Event.ON_RESUME)
        await("1 screenshot from this call")
        assertEquals("nothing asked", emptyList<Any?>(), launched)
    }

    /** A picture picked while others are still going waits its turn and goes too; none is dropped. */
    @Test
    fun aPicturePickedWhileOthersAreGoingWaitsItsTurn() {
        val first = server.hold()
        var n = 0
        server.on("POST", "/api/sessions/$session/screens") {
            if (n == 0) first.await()
            n++
            FakeServer.json(201, """{"data":{"id":"01JSCREENQ$n","index":$n,"at_ms":0,"width":2,"height":2,"trigger":"manual"}}""")
        }
        grant = null
        page()
        tap("Find them")
        await("Add screenshots")
        val add = hasText("Add screenshots") and androidx.compose.ui.test.hasClickAction()
        picked = listOf(png("first.png"))
        compose.onAllNodes(add)[0].performClick()
        pumpUntil("the first on its way") { sent().size == 1 }
        picked = listOf(png("second.png"))
        compose.onAllNodes(add)[0].performClick()
        compose.waitForIdle()
        first.open()
        pumpUntil("both sent") { sent().size == 2 }
    }

    @Test
    fun hidePutsTheLineAwayOnThisRecording() {
        page()
        await("Took screenshots during this call?")
        compose.onNodeWithContentDescription("Hide").performClick()
        pumpUntil("gone") { !has("Took screenshots during this call?") }
        assertTrue(CallShotsStore.dismissed(app, session))
    }

    @Test
    fun anOldCallIsNotAskedAbout() {
        page(item(startMs = start - 3 * 86_400_000L))
        compose.waitForIdle()
        assertTrue("Moments' Add screenshots stays", has("Add screenshots"))
        assertTrue(!has("Took screenshots during this call?"))
    }

    @Test
    fun inUrdu() {
        CallPictures.ours = CallShots { listOf(CallShot(png("u.png"), start + 5_000, 5_000), CallShot(png("v.png"), start + 9_000, 9_000)) }
        page(language = EchoLanguage.Urdu)
        await("اس کال کے")
        assertTrue(has("اسکرین شاٹس"))
        assertTrue(has("شامل کریں"))
    }
}
