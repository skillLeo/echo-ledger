package com.echoledger.mobile.ui.v2

import android.app.Application
import android.provider.MediaStore
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.share.AudioDownloads
import com.echoledger.mobile.ui.v2.library.ShareLineActions
import com.echoledger.mobile.ui.v2.library.ShareLines
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

/** Save audio on the phone, as the computer's: a line in a recording's Share sheet, the voice into Downloads/EchoLedger. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], application = Application::class)
class SaveAudioTest {
    @get:Rule
    val compose = createComposeRule()

    @Test
    fun theShareSheetSavesTheAudioOnlyWhenTheRecordingHasIt() {
        var saved = 0
        var hasAudio by mutableStateOf(true)
        val lines = ShareLineActions({}, {}, {}, {}, {}, {}, saveAudio = { saved++ })
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                ShareLines(whatsApp = true, business = false, hasAudio = hasAudio, working = null, lines = lines)
            }
        }
        compose.onNodeWithText("Save audio").performClick()
        assertEquals(1, saved)
        hasAudio = false
        compose.waitForIdle()
        compose.onNodeWithText("Save audio").assertDoesNotExist()
    }

    @Test
    fun inUrduTheLineSpeaksUrdu() {
        val lines = ShareLineActions({}, {}, {}, {}, {}, {})
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.Urdu) {
                ShareLines(whatsApp = false, business = false, hasAudio = true, working = null, lines = lines)
            }
        }
        compose.onNodeWithText("آڈیو محفوظ کریں").assertExists()
    }

    @Test
    fun theFileGoesIntoDownloadsEchoLedgerWithItsType() {
        assertEquals("audio/mp4", AudioDownloads.mime("Weekly call.m4a"))
        assertEquals("audio/ogg", AudioDownloads.mime("Weekly call.OGG"))
        assertEquals("audio/mpeg", AudioDownloads.mime("a.mp3"))
        assertEquals("audio/wav", AudioDownloads.mime("a.wav"))
        assertEquals("application/octet-stream", AudioDownloads.mime("no extension"))
        val app = ApplicationProvider.getApplicationContext<Application>()
        val file = File(app.cacheDir, "Weekly call.m4a").apply { writeBytes(ByteArray(64) { it.toByte() }) }
        assertTrue(AudioDownloads.save(app.contentResolver, file))
        val insert = shadowOf(app.contentResolver).insertStatements.single()
        assertEquals(MediaStore.Downloads.EXTERNAL_CONTENT_URI, insert.uri)
        assertEquals("Weekly call.m4a", insert.contentValues.getAsString(MediaStore.Downloads.DISPLAY_NAME))
        assertEquals("audio/mp4", insert.contentValues.getAsString(MediaStore.Downloads.MIME_TYPE))
        assertEquals("Download/EchoLedger", insert.contentValues.getAsString(MediaStore.Downloads.RELATIVE_PATH))
    }
}
