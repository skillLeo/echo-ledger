package com.echoledger.mobile.ui.v2.components

import android.Manifest
import android.content.ActivityNotFoundException
import android.content.Intent
import android.content.pm.PackageManager
import android.content.res.Resources
import android.net.Uri
import android.provider.Settings
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import androidx.core.app.ActivityCompat
import androidx.core.content.ContextCompat
import androidx.core.content.FileProvider
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.v2.account.activity
import java.io.File

/** What came of "Take a photo" ([rememberPhotoCamera]). */
enum class PhotoAnswer {
    /** The photo is in the file. */
    Taken,

    /** The person came back without one. */
    NotTaken,

    /** The camera wasn't allowed this time; the next tap asks again. */
    Refused,

    /** The camera is refused for good: Android asks no more, and the next tap opens the app's settings. */
    TurnedOff,

    /** This phone has no camera app, or doesn't let it open. */
    NoCamera;

    /** The sentence for the person ([button]: the name of what they tapped), or null when there is nothing to say. */
    fun words(res: Resources, button: String): String? = when (this) {
        Taken, NotTaken -> null
        Refused -> res.getString(R.string.v2_camera_refused)
        TurnedOff -> res.getString(R.string.v2_camera_off, button)
        NoCamera -> res.getString(R.string.v2_camera_none)
    }
}

/**
 * The one way this app opens the phone's camera app: every "Take a photo" uses it, and no screen launches TakePicture
 * itself. The manifest names CAMERA (the sign-in code's scanner needs it), and to such an app Android refuses the camera
 * app with a SecurityException until the person has allowed the camera. So the function returned here asks first, as the
 * scanner does, and opens the camera the moment it is allowed; refused for good, a tap opens the app's settings.
 *
 * The function gets the file the photo goes into (a folder of `export_paths.xml`), and each call has one answer: the file
 * and what came of it, on the screen that is there then. Android may close and rebuild the screen behind the question or
 * the camera app; what was asked is kept over that. The file is there only when a photo was taken.
 */
@Composable
fun rememberPhotoCamera(onAnswer: (File, PhotoAnswer) -> Unit): (File) -> Unit {
    val context = LocalContext.current
    val answered by rememberUpdatedState(onAnswer)
    var path by rememberSaveable { mutableStateOf<String?>(null) }
    var turnedOff by rememberSaveable { mutableStateOf(false) }

    fun answer(answer: PhotoAnswer) {
        val file = File(path ?: return)
        path = null
        if (answer != PhotoAnswer.Taken) file.delete()
        answered(file, answer)
    }

    // Above the question's launcher: an answer that waited for a rebuilt screen comes as soon as that one is back, and it
    // opens this one.
    val camera = rememberLauncherForActivityResult(ActivityResultContracts.TakePicture()) { taken ->
        answer(if (taken) PhotoAnswer.Taken else PhotoAnswer.NotTaken)
    }

    fun open() {
        val file = File(path ?: return)
        try {
            // An old photo is never read as the new one.
            file.delete()
            file.parentFile?.mkdirs()
            camera.launch(FileProvider.getUriForFile(context, "${context.packageName}.exports", file))
        } catch (_: ActivityNotFoundException) {
            answer(PhotoAnswer.NoCamera)
        } catch (_: IllegalArgumentException) {
            answer(PhotoAnswer.NoCamera)
        } catch (_: SecurityException) {
            // Allowed here, and still refused: the phone's owner (a company) turned its camera off.
            answer(PhotoAnswer.NoCamera)
        }
    }

    fun allowed() = ContextCompat.checkSelfPermission(context, Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED

    // The activity under the context: with another language than the phone's, the screen's context is a wrapper around it.
    fun refusedForGood() = context.activity()?.let {
        !ActivityCompat.shouldShowRequestPermissionRationale(it, Manifest.permission.CAMERA)
    } ?: false

    val question = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
        turnedOff = !granted && refusedForGood()
        when {
            granted -> open()
            turnedOff -> answer(PhotoAnswer.TurnedOff)
            else -> answer(PhotoAnswer.Refused)
        }
    }

    return { file ->
        path = file.path
        when {
            allowed() -> open()

            turnedOff && refusedForGood() -> {
                runCatching {
                    context.startActivity(
                        Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", context.packageName, null))
                    )
                }
                answer(PhotoAnswer.TurnedOff)
            }

            else -> question.launch(Manifest.permission.CAMERA)
        }
    }
}
