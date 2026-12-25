package com.echoledger.mobile.share

import android.os.Bundle
import android.os.SystemClock
import android.view.MotionEvent
import android.widget.Toast
import androidx.activity.compose.setContent
import androidx.activity.viewModels
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.ViewModel
import androidx.lifecycle.lifecycleScope
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.ui.AppLockMachine
import com.echoledger.mobile.ui.DroppedTapNotice
import com.echoledger.mobile.ui.LockInput
import com.echoledger.mobile.ui.LockState
import com.echoledger.mobile.ui.Method
import com.echoledger.mobile.ui.applySecureScreen
import com.echoledger.mobile.ui.lockAvailability
import com.echoledger.mobile.ui.promptUnlock
import com.echoledger.mobile.ui.reconnectUnlockPrompt
import com.echoledger.mobile.ui.refuseObscuredTouches
import com.echoledger.mobile.ui.v2.assistant.ApiGetReady
import com.echoledger.mobile.ui.v2.assistant.AssistantWords
import com.echoledger.mobile.ui.v2.assistant.Attachment
import com.echoledger.mobile.ui.v2.assistant.Attachments
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.shell.OverlayLook
import com.echoledger.mobile.ui.v2.shell.overlaySettings
import com.echoledger.mobile.ui.v2.theme.screenLocale
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/**
 * "Share to EchoLedger" into Call Assistant (V23-24): text, a PDF, a Word file or a photo from another app, added to
 * one of the person's own upcoming preps or to a new interview or client meeting ("Add to:", then "Which part?"). It
 * shows prep titles: with the app lock on, nothing is listed or added before the person unlocks, and the lock follows
 * the app's own rule ([ShareLock]): asked again after the sheet was away longer than Lock after; a configuration
 * change keeps the unlock, a new process always asks again. Its hidden screens keep it out of Recents and screenshots.
 * Shared files are copied into the app's cache only once a box is chosen, and each copy is deleted once sent or
 * refused.
 */
class ShareIntoPrepActivity : FragmentActivity() {
    private lateinit var work: ShareIntoPrep
    private var shared: ShareIntake.Shared? = null

    /** The app lock for this share, in memory only (never in the saved state, which outlives the process). */
    private val lock: ShareLock by viewModels()

    /** The sheet is drawn (the person unlocked, or no lock applies). */
    internal var sheetShown = false
        private set

    override fun dispatchTouchEvent(ev: MotionEvent): Boolean {
        DroppedTapNotice.onTouch(this, ev)
        return super.dispatchTouchEvent(ev)
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        window.refuseObscuredTouches()
        val words = AppWords.resources(this)
        val app = application as EchoLedgerApp
        lifecycleScope.launch {
            app.graph.settings.settings.collect {
                window.applySecureScreen(it.blockScreens)
                if (lock.settings != null) {
                    lock.settings = it
                    lock.machine.onSettingsChanged(lockInput(it))
                }
            }
        }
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
            lock.settings = settings
            lock.machine.onSettingsLoaded(lockInput(settings))
            unlockThen { lifecycleScope.launch { work.load() } }
        }
    }

    private fun lockInput(settings: AppSettings) =
        LockInput(settings.appLockEnabled, lockAvailability(this).method != Method.None, settings.lockAfterMs)

    /** Shows the sheet, once unlocked when the lock is on ([then] after it shows); a cancelled unlock closes it. */
    private fun unlockThen(then: () -> Unit = {}) {
        val done: (Boolean) -> Unit = { ok ->
            lock.prompting = false
            if (ok) lock.machine.onUnlockSucceeded()
            if (lock.machine.state == LockState.Locked) {
                finish()
            } else {
                showSheet()
                then()
            }
        }
        when {
            lock.machine.state != LockState.Locked -> done(true)

            // Made again while the prompt showed (dark mode, the text size): a fingerprint or face prompt answers here.
            // The system PIN, pattern or password screen answers only the sheet that opened it, so it is asked again:
            // the sheet is never left empty.
            lock.prompting ->
                if (lockAvailability(this).method == Method.Biometric) reconnectUnlockPrompt(this, done) else prompt(this, done)

            else -> {
                lock.prompting = true
                prompt(this, done)
            }
        }
    }

    override fun onStop() {
        super.onStop()
        // Made again for a configuration change: that is not leaving it.
        if (!isChangingConfigurations) lock.settings?.let { lock.machine.onStop(lockInput(it)) }
    }

    override fun onStart() {
        super.onStart()
        // Made again while away (dark mode changed meanwhile): the settings kept with the lock still say Lock after.
        val now = lock.settings ?: return
        lock.machine.onStart(lockInput(now))
        if (lock.machine.state == LockState.Locked && sheetShown) {
            // Away longer than Lock after: nothing shows until the person unlocks again.
            sheetShown = false
            setContent {}
            unlockThen()
        }
    }

    private fun showSheet() {
        sheetShown = true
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

    internal companion object {
        /** Asks the person to unlock (fingerprint, face or the screen lock); tests answer it themselves. */
        var prompt: (FragmentActivity, (Boolean) -> Unit) -> Unit = { activity, done -> promptUnlock(activity, onResult = done) }
    }
}

/**
 * The share sheet's app lock, as the app's ([AppLockMachine], Lock after included). Kept by a view model, so it lives
 * through a configuration change in memory only: the saved state outlives the process, and a new process asks again.
 */
class ShareLock : ViewModel() {
    val machine = AppLockMachine(SystemClock::elapsedRealtime)

    /**
     * The settings as last read: the lock's input when the sheet goes to the background and comes back, also for an
     * instance made again meanwhile, which hasn't read them yet when it starts.
     */
    var settings: AppSettings? = null

    /** An unlock prompt is showing. */
    var prompting = false
}
