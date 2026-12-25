package com.echoledger.mobile.ui.v2

import android.Manifest
import android.content.ActivityNotFoundException
import android.content.pm.PackageManager
import android.net.Uri
import android.provider.Settings
import androidx.activity.compose.LocalActivityResultRegistryOwner
import androidx.activity.result.ActivityResultRegistry
import androidx.activity.result.ActivityResultRegistryOwner
import androidx.activity.result.contract.ActivityResultContract
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveableStateHolder
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.core.app.ActivityOptionsCompat
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AccountDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.account.ProfilePage
import com.echoledger.mobile.ui.v2.assistant.AssistantHost
import com.echoledger.mobile.ui.v2.assistant.AssistantPageView
import com.echoledger.mobile.ui.v2.assistant.AttachHow
import com.echoledger.mobile.ui.v2.assistant.CallKind
import com.echoledger.mobile.ui.v2.assistant.FakeGetReady
import com.echoledger.mobile.ui.v2.assistant.rememberAssistantHost
import com.echoledger.mobile.ui.v2.components.PhotoAnswer
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.components.rememberPhotoCamera
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * "Take a photo" in Profile and in a box of Get ready: the camera is asked for first. EchoLedger names CAMERA in its
 * manifest, and Android refuses the camera app to such an app until the person has allowed it: before, the tap closed the
 * app in Profile and did nothing in Get ready for everybody who had never scanned a QR code.
 */
class TakePhotoTest : ScreenTest() {
    /** The phone: its question about the camera and its camera app stay open until the test answers. */
    private inner class Phone : ActivityResultRegistryOwner {
        val asked = mutableListOf<String>()
        val opened = mutableListOf<Uri>()
        var choosing = 0
        var hasCameraApp = true
        private var question = 0
        private var camera = 0

        override val activityResultRegistry: ActivityResultRegistry = object : ActivityResultRegistry() {
            override fun <I : Any?, O : Any?> onLaunch(
                requestCode: Int,
                contract: ActivityResultContract<I, O>,
                input: I,
                options: ActivityOptionsCompat?
            ) {
                when (contract) {
                    is ActivityResultContracts.RequestPermission -> {
                        asked += input.toString()
                        question = requestCode
                    }

                    is ActivityResultContracts.TakePicture -> {
                        // As Android answers an app that names the permission and wasn't allowed it.
                        if (namesCamera() && !cameraAllowed()) {
                            throw SecurityException("Permission Denial: IMAGE_CAPTURE with revoked permission android.permission.CAMERA")
                        }
                        if (!hasCameraApp) throw ActivityNotFoundException("No Activity found to handle IMAGE_CAPTURE")
                        opened += input as Uri
                        camera = requestCode
                    }

                    else -> choosing++
                }
            }
        }

        private fun namesCamera() = app.packageManager.getPackageInfo(app.packageName, PackageManager.GET_PERMISSIONS)
            .requestedPermissions.orEmpty().contains(Manifest.permission.CAMERA)

        private fun cameraAllowed() = app.checkSelfPermission(Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED

        /** The person answers the question. */
        fun answer(allow: Boolean) {
            if (allow) allowCamera()
            compose.runOnIdle { activityResultRegistry.dispatchResult(question, allow) }
            compose.waitForIdle()
        }

        /** The person takes the photo, or comes back without one. */
        fun photo(taken: Boolean) {
            if (taken) file().writeBytes(byteArrayOf(1, 2, 3))
            compose.runOnIdle { activityResultRegistry.dispatchResult(camera, taken) }
            compose.waitForIdle()
        }

        /** The file the camera app was given. */
        fun file() = File(app.cacheDir, "camera/${opened.last().lastPathSegment}")
    }

    private val phone by lazy { Phone() }
    private val askedOnce = listOf(Manifest.permission.CAMERA)

    @Before
    fun freshFileProvider() = V2Testing.freshFileProvider()

    private fun allowCamera() = shadowOf(app).grantPermissions(Manifest.permission.CAMERA)

    /** Android asks again after this refusal (without it, the refusal is for good). */
    private fun canBeAskedAgain() = shadowOf(app.packageManager).setShouldShowRequestPermissionRationale(Manifest.permission.CAMERA, true)

    private fun says(id: Int, vararg args: Any, language: EchoLanguage = EchoLanguage.English) =
        V2Testing.resources(language).getString(id, *args)

    private fun assertSettingsOpened() {
        val opened = shadowOf(app).nextStartedActivity
        assertNotNull("app settings should open", opened)
        assertEquals(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, opened.action)
        assertEquals("package:${app.packageName}", opened.data.toString())
    }

    // ---- Profile ----------------------------------------------------------------------------------------------------------

    private fun profile(language: EchoLanguage = EchoLanguage.English) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            CompositionLocalProvider(
                LocalEchoToasts provides rememberEchoToastState(),
                LocalActivityResultRegistryOwner provides phone
            ) {
                ProfilePage(
                    AccountDto(name = "Sana Malik", email = "sana@example.com", emailVerified = true),
                    onChanged = {},
                    onEmail = {},
                    onBack = {}
                )
            }
        }
    }

    private fun tap(text: String) {
        compose.onNodeWithText(text).performClick()
        compose.waitForIdle()
    }

    @Test
    fun theFirstTapAsksForTheCameraAndOpensItOnceAllowedWithoutASecondTap() {
        profile()
        tap("Take a photo")
        assertEquals(askedOnce, phone.asked)
        assertTrue("no camera before the answer", phone.opened.isEmpty())

        phone.answer(allow = true)
        assertEquals("profile.jpg", phone.opened.single().lastPathSegment)

        phone.photo(taken = true)
        pumpUntil("the photo was read") { !phone.file().exists() }
        compose.onAllNodesWithText(says(R.string.v2_camera_refused)).assertCountEquals(0)
    }

    @Test
    fun allowedAlreadyTheCameraOpensAtOnceAndAnOldPhotoIsGone() {
        allowCamera()
        val old = File(app.cacheDir, "camera/profile.jpg").apply {
            parentFile!!.mkdirs()
            writeBytes(byteArrayOf(9))
        }
        profile()
        tap("Take a photo")
        assertTrue("nothing to ask", phone.asked.isEmpty())
        assertEquals(1, phone.opened.size)
        assertFalse("an old photo is never read as the new one", old.exists())
    }

    @Test
    fun refusedItSaysSoTheNextTapAsksAgainAndAPhotoCanStillBeChosen() {
        canBeAskedAgain()
        profile()
        tap("Take a photo")
        phone.answer(allow = false)
        compose.onNodeWithText("Allow the camera to take a photo, or choose a photo from this phone.").assertIsDisplayed()

        tap("Choose a photo")
        assertEquals("the phone's photo picker", 1, phone.choosing)

        tap("Take a photo")
        assertEquals("asked again", 2, phone.asked.size)
        phone.answer(allow = true)
        assertEquals(1, phone.opened.size)
        phone.photo(taken = false)
        compose.onAllNodesWithText(says(R.string.v2_camera_refused)).assertCountEquals(0)
    }

    @Test
    fun refusedForGoodTheNextTapOpensTheAppSettingsAndOnceAllowedThereTheCameraOpens() {
        profile()
        tap("Take a photo")
        phone.answer(allow = false)
        val off = "Camera access is turned off for EchoLedger. Tap Take a photo again to open the app settings and allow it, " +
            "or choose a photo."
        compose.onNodeWithText(off).assertIsDisplayed()
        assertNull("the settings wait for a tap", shadowOf(app).nextStartedActivity)

        tap("Take a photo")
        assertSettingsOpened()
        assertEquals("not asked again", askedOnce, phone.asked)
        compose.onNodeWithText(off).assertIsDisplayed()

        allowCamera()
        tap("Take a photo")
        assertEquals(1, phone.opened.size)
    }

    /** With another language than the phone's, the page's context is a wrapper around the activity. */
    @Test
    fun refusedForGoodIsKnownInUrduOnAnEnglishPhoneToo() {
        profile(EchoLanguage.Urdu)
        val take = says(R.string.v2_acct_picture_take, language = EchoLanguage.Urdu)
        tap(take)
        phone.answer(allow = false)
        compose.onNodeWithText(says(R.string.v2_camera_off, take, language = EchoLanguage.Urdu)).assertIsDisplayed()
        tap(take)
        assertSettingsOpened()
    }

    @Test
    fun aPhoneWithoutACameraAppSaysSo() {
        allowCamera()
        phone.hasCameraApp = false
        profile()
        tap("Take a photo")
        compose.onNodeWithText("No camera app was found on this phone.").assertIsDisplayed()
    }

    // ---- a box of Get ready ------------------------------------------------------------------------------------------------

    private val data = FakeGetReady()
    private lateinit var host: AssistantHost

    @Composable
    private fun GetReady() = EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
        CompositionLocalProvider(LocalActivityResultRegistryOwner provides phone) {
            host = rememberAssistantHost({}, data)
            host.page?.let { AssistantPageView(host, it) }
        }
    }

    private fun attachPhoto(section: String = "job") {
        compose.runOnIdle { host.box.attach(section, AttachHow.Camera) }
        compose.waitForIdle()
    }

    private fun sent() = data.calls.filter { it.startsWith("file ") }

    @Test
    fun aBoxAsksForTheCameraFirstAndThePhotoGoesIntoThatBox() {
        show { GetReady() }
        compose.runOnIdle { host.choose(CallKind.Interview) }
        attachPhoto()
        assertEquals(askedOnce, phone.asked)

        phone.answer(allow = true)
        phone.photo(taken = true)
        pumpUntil("the photo was sent") { sent().isNotEmpty() }
        assertEquals(listOf("file p1 job image/jpeg"), sent())
        pumpUntil("its copy is gone") { !phone.file().exists() }
    }

    @Test
    fun aRefusalIsSaidUnderTheBoxAndRefusedForGoodTheNextTapOpensTheAppSettings() {
        show { GetReady() }
        compose.runOnIdle { host.choose(CallKind.Interview) }
        canBeAskedAgain()
        attachPhoto()
        phone.answer(allow = false)
        compose.onNodeWithText("Allow the camera to take a photo, or choose a photo from this phone.").assertExists()

        shadowOf(app.packageManager).setShouldShowRequestPermissionRationale(Manifest.permission.CAMERA, false)
        attachPhoto()
        phone.answer(allow = false)
        val off = "Camera access is turned off for EchoLedger. Tap Camera again to open the app settings and allow it, or choose a photo."
        compose.onNodeWithText(off).assertExists()

        attachPhoto()
        assertSettingsOpened()
        compose.onNodeWithText(off).assertExists()
        assertTrue("nothing was sent", sent().isEmpty())
    }

    @Test
    fun aBoxOnAPhoneWithoutACameraAppSaysSo() {
        allowCamera()
        phone.hasCameraApp = false
        show { GetReady() }
        compose.runOnIdle { host.choose(CallKind.Interview) }
        attachPhoto()
        compose.onNodeWithText("No camera app was found on this phone.").assertExists()
    }

    @Test
    fun aPageRebuiltWhileTheQuestionIsOpenComesBackAndItsBoxGetsThePhoto() {
        val again = StateRestorationTester(compose)
        again.setContent { GetReady() }
        compose.runOnIdle { host.choose(CallKind.Interview) }
        // Something of this session is on the server already: the same one must come back, not a new one.
        compose.runOnIdle { host.box.attach("cv", AttachHow.Camera) }
        phone.answer(allow = true)
        phone.photo(taken = true)
        pumpUntil("the first photo was sent") { sent().size == 1 }
        shadowOf(app).denyPermissions(Manifest.permission.CAMERA)

        attachPhoto("job")
        val before = host
        again.emulateSavedInstanceStateRestore()
        assertTrue("another host", host !== before)
        pumpUntil("the page is back") { host.page != null }

        phone.answer(allow = true)
        assertEquals("the camera opens for the box asked before", 2, phone.opened.size)
        phone.photo(taken = true)
        pumpUntil("the photo was sent") { sent().size == 2 }
        assertEquals("file p1 job image/jpeg", sent().last())
    }

    @Test
    fun aPageRebuiltWithNothingAskedDoesNotOpenByItself() {
        val again = StateRestorationTester(compose)
        again.setContent { GetReady() }
        compose.runOnIdle { host.choose(CallKind.Interview) }
        attachPhoto()
        phone.answer(allow = true)
        phone.photo(taken = false)
        compose.runOnIdle { host.back() }
        again.emulateSavedInstanceStateRestore()
        compose.waitForIdle()
        assertNull(host.page)
        assertFalse("nothing left behind", phone.file().exists())
    }

    // ---- both --------------------------------------------------------------------------------------------------------------

    /** Android may hand the answer over before the rebuilt screen is there: it is done as soon as that is. */
    @Test
    fun anAnswerThatWaitedForTheRebuiltScreenOpensTheCameraForTheSameFile() {
        var there by mutableStateOf(true)
        var take: ((File) -> Unit)? = null
        val answers = mutableListOf<Pair<File, PhotoAnswer>>()
        show {
            CompositionLocalProvider(LocalActivityResultRegistryOwner provides phone) {
                val kept = rememberSaveableStateHolder()
                if (there) kept.SaveableStateProvider("page") { take = rememberPhotoCamera { file, answer -> answers += file to answer } }
            }
        }
        val file = File(app.cacheDir, "camera/one.jpg")
        compose.runOnIdle { take!!(file) }
        compose.runOnIdle { there = false }
        phone.answer(allow = true)
        assertTrue("nobody there to open it", phone.opened.isEmpty())

        compose.runOnIdle { there = true }
        compose.waitForIdle()
        assertEquals("one.jpg", phone.opened.single().lastPathSegment)
        phone.photo(taken = true)
        assertEquals(listOf(file.path to PhotoAnswer.Taken), answers.map { it.first.path to it.second })
    }
}
