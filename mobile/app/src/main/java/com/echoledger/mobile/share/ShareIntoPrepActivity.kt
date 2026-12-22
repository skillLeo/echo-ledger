package com.echoledger.mobile.share

import android.os.Bundle
import android.widget.Toast
import androidx.activity.compose.setContent
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.lifecycleScope
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.R
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.ui.applySecureScreen
import com.echoledger.mobile.ui.promptUnlock
import com.echoledger.mobile.ui.v2.assistant.ApiGetReady
import com.echoledger.mobile.ui.v2.assistant.AssistantWords
import com.echoledger.mobile.ui.v2.assistant.Attachment
import com.echoledger.mobile.ui.v2.assistant.Attachments
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.shell.OverlayLook
import com.echoledger.mobile.ui.v2.shell.overlaySettings
import com.echoledger.mobile.ui.v2.theme.screenLocale
import kotlin.coroutines.resume
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withContext

/**
 * "Share to EchoLedger" into Call Assistant (V23-24): text, a PDF, a Word file or a photo from another app, added to
 * one of the person's own upcoming preps or to a new interview or client meeting ("Add to:", then "Which part?"). It
 * shows prep titles: with the app lock on, nothing is listed or added before the person unlocks (as the app itself
 * asks), and its hidden screens keep it out of Recents and screenshots as well. Shared files are copied into the app's
 * cache only once a box is chosen, and each copy is deleted once sent or refused.
 */
class ShareIntoPrepActivity : FragmentActivity() {
    private lateinit var work: ShareIntoPrep
    private var shared: ShareIntake.Shared? = null

    /** Unlocked once for this share: the sheet made again (a turn, dark mode, the text size) doesn't ask again. */
    private var unlockedHere = false

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        unlockedHere = savedInstanceState?.getBoolean(UNLOCKED) == true
        val words = AppWords.resources(this)
        val app = application as EchoLedgerApp
        lifecycleScope.launch { app.graph.settings.settings.collect { window.applySecureScreen(it.blockScreens) } }
        val given = ShareIntake.parse(intent, this)
        if (given == null || given is ShareIntake.Shared.Refused) {
            val line = if (given == null) R.string.ca_share_nothing else R.string.ca_err_file_unreadable
            Toast.makeText(this, words.getString(line), Toast.LENGTH_LONG).show()
            finish()
            return
        }
        // Some files were this app's own (never read): the rest are added, and the person hears that one wasn't.
        if (given is ShareIntake.Shared.Files && given.dropped > 0) {
            Toast.makeText(this, words.getString(R.string.ca_err_file_unreadable), Toast.LENGTH_LONG).show()
        }
        shared = given
        work = ShareIntoPrep(ApiGetReady { app.graph.api() }, words)
        lifecycleScope.launch {
            val settings = app.graph.settings.current()
            if (!settings.paired) {
                Toast.makeText(this@ShareIntoPrepActivity, words.getString(R.string.ca_share_sign_in), Toast.LENGTH_LONG).show()
                finish()
                return@launch
            }
            // The app lock: unlocked first, before any prep's title is read or anything is added.
            if (settings.appLockEnabled && !unlockedHere) {
                if (!unlocked()) {
                    finish()
                    return@launch
                }
                unlockedHere = true
            }
            showSheet()
            work.load()
        }
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        outState.putBoolean(UNLOCKED, unlockedHere)
    }

    /** The person unlocks (fingerprint, face or the screen lock); a phone with nothing to unlock with lets them in. */
    private suspend fun unlocked(): Boolean = suspendCancellableCoroutine { done ->
        promptUnlock(this) { ok -> if (done.isActive) done.resume(ok) }
    }

    private fun showSheet() {
        val app = application as EchoLedgerApp
        setContent {
            val settings by app.graph.liveSettings.collectAsState()
            val dark = when (settings?.themeMode) {
                "light" -> false
                "dark" -> true
                else -> isSystemInDarkTheme()
            }
            OverlayLook(overlaySettings(this), dark = dark) {
                val step by work.step.collectAsState()
                val context = LocalContext.current
                EchoBottomSheet(onDismiss = ::finish, title = stringResource(R.string.ca_share_title)) {
                    ShareChooserBody(
                        step,
                        onChoose = work::choose,
                        onPart = { target, section -> add(target, section) },
                        onDone = ::finish,
                        whenOf = { iso ->
                            AssistantWords.whenOf(iso, screenLocale(), android.text.format.DateFormat.is24HourFormat(context))
                        }
                    )
                }
            }
        }
    }

    /** Copies what was shared (files) and adds it to [section] of [target], on the app's scope so a turn doesn't stop it. */
    private fun add(target: ShareTarget, section: String) {
        val what = shared ?: return
        val app = application as EchoLedgerApp
        val words = AppWords.resources(this)
        val context = applicationContext
        app.graph.scope.launch {
            val text = (what as? ShareIntake.Shared.Words)?.text
            val files = mutableListOf<Attachment>()
            if (what is ShareIntake.Shared.Files) {
                for (f in what.files) {
                    val photo = (context.contentResolver.getType(f.uri) ?: f.mime).startsWith("image/")
                    val most = work.maxBytes(target, photo)
                    when (val copy = withContext(Dispatchers.IO) { Attachments.copy(context, f.uri, most) }) {
                        is Attachments.Copy.Ready -> files += copy.attachment

                        else -> {
                            files.forEach { it.file.delete() }
                            val line = when (copy) {
                                Attachments.Copy.WrongType -> words.getString(R.string.ca_err_file_type)

                                Attachments.Copy.TooLarge -> if (photo) {
                                    words.getString(R.string.ca_err_photo_too_large)
                                } else {
                                    words.getString(R.string.ca_err_file_too_large, (most / (1024 * 1024)).toInt())
                                }

                                else -> words.getString(R.string.ca_err_file_unreadable)
                            }
                            work.failed(line)
                            return@launch
                        }
                    }
                }
            }
            work.add(target, section, text, files)
        }
    }

    private companion object {
        /** Saved with the sheet: it was unlocked already. */
        const val UNLOCKED = "unlocked"
    }
}
