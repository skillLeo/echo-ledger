package com.echoledger.mobile.ui

import android.app.Activity
import android.app.Dialog
import android.app.KeyguardManager
import android.content.Context
import android.content.ContextWrapper
import android.content.Intent
import android.os.SystemClock
import android.view.MotionEvent
import android.view.Window
import android.view.WindowManager
import android.widget.Toast
import androidx.activity.ComponentActivity
import androidx.activity.result.ActivityResultLauncher
import androidx.activity.result.contract.ActivityResultContracts
import androidx.biometric.BiometricManager
import androidx.biometric.BiometricPrompt
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Lock
import androidx.compose.material.icons.rounded.Fingerprint
import androidx.compose.material3.Icon
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.core.content.ContextCompat
import androidx.fragment.app.FragmentActivity
import com.echoledger.mobile.R
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.notify.AppWords
import java.util.UUID

/**
 * What may unlock the app. The lock is a UI gate (no key is bound to it), so a Class 2 biometric such as face unlock
 * or the device PIN/pattern/password is enough. `AuthenticatorUtils.isSupportedCombination` (androidx.biometric 1.1.0)
 * accepts this pair on every API level; `BIOMETRIC_STRONG or DEVICE_CREDENTIAL` is refused on API 28-29.
 */
const val AUTHENTICATORS = BiometricManager.Authenticators.BIOMETRIC_WEAK or BiometricManager.Authenticators.DEVICE_CREDENTIAL

private const val PROMPT_TITLE = "Unlock EchoLedger"
private const val PROMPT_SUBTITLE = "Your recordings and transcripts are protected"

/**
 * How this phone can unlock the app, checked at the moment of the call (the user may add or remove a screen lock at
 * any time). `canAuthenticate` delegates to the platform on API 30+; on API 29 it reports success exactly when the
 * keyguard is secured with a credential (androidx.biometric 1.1.0 `canAuthenticateCompat`).
 */
fun lockAvailability(context: Context): LockAvailability {
    val status = BiometricManager.from(context).canAuthenticate(AUTHENTICATORS)
    val deviceSecure = context.getSystemService(KeyguardManager::class.java)?.isDeviceSecure == true
    return lockAvailability(status, deviceSecure)
}

/** True when the phone can lock with a fingerprint/face or a device PIN/pattern/password. */
fun biometricAvailable(activity: FragmentActivity): Boolean = lockAvailability(activity).method != Method.None

/** Asks the user to authenticate; `onResult(true)` on success, `false` when the prompt was cancelled or failed. */
fun interface UnlockPrompter {
    /** [turnsOff]: this unlock switches App lock off, and the phone's question says that. */
    fun prompt(turnsOff: Boolean, onResult: (Boolean) -> Unit)
}

/** The prompter of the hosting activity (MainActivity provides it), so screens can ask for an unlock. */
val LocalUnlockPrompter = staticCompositionLocalOf<UnlockPrompter?> { null }

/** A prompter for the activity hosting this composition, or null when it is not a [FragmentActivity]. */
@Composable
fun rememberUnlockPrompter(): UnlockPrompter? {
    val activity = LocalContext.current.findFragmentActivity() ?: return null
    return remember(activity) { UnlockPrompter { turnsOff, onResult -> promptUnlock(activity, turnsOff, onResult = onResult) } }
}

/**
 * Lets a change of App lock happen after one unlock by [prompter], and not at all when that is refused or cancelled: the lock
 * goes on only for somebody who can open it again, and off only for somebody who may open it. While the lock is on
 * ([lockIsOn]) the change turns it off, and the phone's question says so. One prompt at a time. A phone without a screen
 * lock has nothing to ask for, and the change happens at once ([promptUnlock]).
 */
@Composable
fun rememberUnlockFirst(prompter: UnlockPrompter?, lockIsOn: Boolean): (change: () -> Unit) -> Unit {
    var prompting by remember { mutableStateOf(false) }
    return { change ->
        if (prompter != null && !prompting) {
            prompting = true
            prompter.prompt(turnsOff = lockIsOn) { ok ->
                prompting = false
                if (ok) change()
            }
        }
    }
}

/**
 * The title of the phone's question and the line under it. Who is handed the phone back must not turn App lock off unawares,
 * so that question says what it is for, in the app's language, and nothing else.
 */
private fun promptWords(context: Context, turnsOff: Boolean): Pair<String, String?> =
    if (turnsOff) AppWords.resources(context).getString(R.string.v2_priv_lock_turn_off) to null else PROMPT_TITLE to PROMPT_SUBTITLE

/**
 * Prompts for a fingerprint, face or the device credential. [onResult] fires with true on success and false when the
 * user cancels or authentication fails. When the phone has nothing to unlock with (the screen lock was removed after
 * the app lock was switched on) it reports success at once, so the user is never trapped behind the cover.
 *
 * [confirmCredential] launches the system confirm-credential screen and reports whether it returned `RESULT_OK`; it is
 * used only where BiometricPrompt cannot authenticate but a PIN, pattern or password is set.
 */
fun promptUnlock(
    activity: FragmentActivity,
    turnsOff: Boolean = false,
    confirmCredential: (Intent, (Boolean) -> Unit) -> Unit = { intent, done -> activity.launchOnce(intent, done) },
    onResult: (Boolean) -> Unit
) {
    when (lockAvailability(activity).method) {
        Method.None -> onResult(true)

        Method.Biometric -> showBiometricPrompt(activity, turnsOff, onResult)

        Method.Keyguard -> {
            val (title, line) = promptWords(activity, turnsOff)
            // Deprecated in API 29 in favour of BiometricPrompt; used only when BiometricManager reports that
            // BiometricPrompt cannot authenticate. Returns null when the device is not secure.
            @Suppress("DEPRECATION")
            val intent = activity.getSystemService(KeyguardManager::class.java)
                ?.createConfirmDeviceCredentialIntent(title, line)
            if (intent == null) onResult(true) else confirmCredential(intent, onResult)
        }
    }
}

/**
 * After the activity was recreated (rotation) while a prompt was showing, routes that prompt's result to [onResult].
 * androidx.biometric drops the old callback when the activity is destroyed; constructing a BiometricPrompt sets the
 * new one without showing anything.
 */
fun reconnectUnlockPrompt(activity: FragmentActivity, onResult: (Boolean) -> Unit) {
    if (lockAvailability(activity).method == Method.Biometric) biometricPrompt(activity, onResult)
}

private fun biometricPrompt(activity: FragmentActivity, onResult: (Boolean) -> Unit) = BiometricPrompt(
    activity,
    ContextCompat.getMainExecutor(activity),
    object : BiometricPrompt.AuthenticationCallback() {
        override fun onAuthenticationSucceeded(result: BiometricPrompt.AuthenticationResult) = onResult(true)

        // User cancelled, too many attempts or the system dismissed the prompt: the app stays locked. A single
        // rejected finger (onAuthenticationFailed) keeps the prompt open, so it reports nothing.
        override fun onAuthenticationError(code: Int, message: CharSequence) = onResult(false)
    }
)

private fun showBiometricPrompt(activity: FragmentActivity, turnsOff: Boolean, onResult: (Boolean) -> Unit) {
    val prompt = biometricPrompt(activity, onResult)
    val (title, line) = promptWords(activity, turnsOff)
    // No negative button: PromptInfo.Builder.build() throws when one is set while DEVICE_CREDENTIAL is allowed
    // (androidx.biometric 1.1.0); the system prompt then offers the PIN/pattern/password itself.
    prompt.authenticate(
        BiometricPrompt.PromptInfo.Builder()
            .setTitle(title)
            .setSubtitle(line)
            .setAllowedAuthenticators(AUTHENTICATORS)
            .build()
    )
}

/**
 * Starts [intent] for a result through the activity's Activity Result registry with a one-shot key. Registering
 * without a lifecycle owner is allowed at any time; the launcher must then be unregistered by hand
 * (`ActivityResultRegistry.register(key, contract, callback)`).
 *
 * An answer that arrives after the activity was recreated, or after Android ended the app behind that screen, finds no
 * callback, but the registry keeps it under its key, in the saved state too, and gives it to the next question with that
 * key. So a key never comes twice, not in the next process either (a count would begin again there): the app stays locked,
 * and App lock stays on, rather than unlocking on a stale answer.
 */
private fun ComponentActivity.launchOnce(intent: Intent, onResult: (Boolean) -> Unit) {
    var launcher: ActivityResultLauncher<Intent>? = null
    launcher = activityResultRegistry.register(
        "echoledger.unlock.${UUID.randomUUID()}",
        ActivityResultContracts.StartActivityForResult()
    ) { result ->
        launcher?.unregister()
        onResult(result.resultCode == Activity.RESULT_OK)
    }
    launcher.launch(intent)
}

private tailrec fun Context.findFragmentActivity(): FragmentActivity? = when (this) {
    is FragmentActivity -> this
    is ContextWrapper -> baseContext.findFragmentActivity()
    else -> null
}

/**
 * Who wants FLAG_SECURE on one window: Block screenshots of EchoLedger ([lock], the app lock's "hide content" until
 * 2.0.5) and each secret screen showing now ([screens], the two-step key and the recovery codes). The flag is on while
 * any of them wants it, so a secret screen closing never clears the block, and turning the block off never uncovers a
 * secret screen.
 */
internal class SecureHolds {
    var lock = false
    var screens = 0
    val wanted: Boolean get() = lock || screens > 0
}

private val holdsByWindow = java.util.WeakHashMap<Window, SecureHolds>()

/** This window's [SecureHolds] (main thread only, like the window itself). */
private val Window.secureHolds: SecureHolds get() = holdsByWindow.getOrPut(this) { SecureHolds() }

private fun Window.refreshSecure() {
    if (secureHolds.wanted) {
        setFlags(WindowManager.LayoutParams.FLAG_SECURE, WindowManager.LayoutParams.FLAG_SECURE)
    } else {
        clearFlags(WindowManager.LayoutParams.FLAG_SECURE)
    }
}

/**
 * Taps that reach this window through another app's window on top of it (a tapjacking overlay) are dropped: Android
 * marks them obscured (MotionEvent.FLAG_WINDOW_IS_OBSCURED). The app's own windows (the pill, the bubbles) and the
 * system's never count. Android 12 and later refuse most such taps themselves; Android 10 and 11 need this.
 */
fun Window.refuseObscuredTouches() {
    decorView.filterTouchesWhenObscured = true
}

/**
 * Says why a tap did nothing: it came through another app's window (a screen filter, a bubble), so the screen dropped it
 * ([refuseObscuredTouches]). Each screen shows it every touch first (Activity.dispatchTouchEvent comes before the
 * window's own check), and each floating window too ([onWindowTouch]). At most once in [EVERY_MS], whichever it was.
 */
internal object DroppedTapNotice {
    const val EVERY_MS = 60_000L
    private var saidAt: Long? = null

    fun onTouch(context: Context, event: MotionEvent) = say(context, event, R.string.v2_tap_covered)

    /**
     * The same for a floating window, which lies over other apps: its words leave our name out, and nothing is said while
     * a screen share is reported, because Android draws the app's icon beside a toast and everyone in the share sees it.
     */
    fun onWindowTouch(context: Context, event: MotionEvent) {
        if (!ShareGuard.shared.value) say(context, event, R.string.v2_tap_covered_window)
    }

    private fun say(context: Context, event: MotionEvent, words: Int) {
        if (event.actionMasked != MotionEvent.ACTION_DOWN) return
        if ((event.flags and MotionEvent.FLAG_WINDOW_IS_OBSCURED) == 0) return
        val now = SystemClock.elapsedRealtime()
        if (saidAt?.let { now - it < EVERY_MS } == true) return
        saidAt = now
        Toast.makeText(context, AppWords.resources(context).getString(words), Toast.LENGTH_LONG).show()
    }

    /** For tests: as if nothing was said yet. */
    fun reset() {
        saidAt = null
    }
}

/**
 * The window this is composed in drops taps that come through another app's window, like the app's screens
 * ([refuseObscuredTouches]). Dialogs, sheets, menus and pop-ups open windows of their own, which the screen's setting
 * doesn't reach: the app opens them through the ones in ui/design/Dialogs.kt, which call this in their content.
 */
@Composable
fun RefuseObscuredTouches() {
    val view = LocalView.current
    SideEffect { view.rootView.filterTouchesWhenObscured = true }
}

/** Shows a dialog of the platform's own (the date and time pickers) whose window drops taps through another app's window. */
fun Dialog.showRefusingObscuredTouches() {
    show()
    window?.refuseObscuredTouches()
}

/** Hides the window's content in Recents and blocks screenshots and screen recording while [secure] is true. */
fun Window.applySecureScreen(secure: Boolean) {
    secureHolds.lock = secure
    refreshSecure()
}

/** A secret screen holds FLAG_SECURE on this window until the returned release is called (once). */
fun Window.holdSecure(): () -> Unit {
    secureHolds.screens++
    refreshSecure()
    var released = false
    return {
        if (!released) {
            released = true
            secureHolds.screens = (secureHolds.screens - 1).coerceAtLeast(0)
            refreshSecure()
        }
    }
}

/** While this is composed its window carries FLAG_SECURE: no screenshot, recording or Recents picture of a secret. */
@Composable
fun SecureWhileShown() {
    val window = LocalContext.current.findActivity()?.window ?: return
    DisposableEffect(window) {
        val release = window.holdSecure()
        onDispose { release() }
    }
}

private tailrec fun Context.findActivity(): Activity? = when (this) {
    is Activity -> this
    is ContextWrapper -> baseContext.findActivity()
    else -> null
}

/** Neutral first frame while the stored settings load: background and brand mark, nothing else. */
@Composable
fun StartupSplash() {
    Box(Modifier.fillMaxSize().background(Brand.Background).testTag("startup-splash"), contentAlignment = Alignment.Center) {
        Box(Modifier.size(72.dp).clip(RoundedCornerShape(22.dp)).background(Brand.Gradient), contentAlignment = Alignment.Center) {
            Image(painterResource(R.drawable.ic_launcher_foreground), contentDescription = null, modifier = Modifier.size(72.dp))
        }
    }
}

/** Full-screen lock cover shown until the user authenticates. Nothing else is composed while it is shown. */
@Composable
fun LockScreen(onUnlock: () -> Unit) {
    // Since v1.3: the app mark, one line, a 64 dp fingerprint button and "Use PIN" (the same prompt offers the PIN).
    val type = LocalEchoType.current
    Column(
        Modifier.fillMaxSize().background(Brand.Background).padding(Space.s6),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.Center
    ) {
        AppMark(56.dp)
        Text("EchoLedger is locked", style = type.titleM, color = Brand.Text, modifier = Modifier.padding(top = Space.s5))
        Text(
            "Unlock with your fingerprint, face or device PIN.",
            style = type.bodyM,
            color = Brand.Muted,
            textAlign = TextAlign.Center,
            modifier = Modifier.padding(top = Space.s2)
        )
        Box(
            Modifier.padding(top = Space.s6).size(64.dp).clip(CircleShape).background(LocalEchoColors.current.accentStrong)
                .clickable(role = androidx.compose.ui.semantics.Role.Button, onClickLabel = "Unlock", onClick = onUnlock)
                .semantics { contentDescription = "Unlock" },
            contentAlignment = Alignment.Center
        ) {
            Icon(
                Icons.Rounded.Fingerprint,
                contentDescription = null,
                tint = LocalEchoColors.current.onAccent,
                modifier = Modifier.size(32.dp)
            )
        }
        com.echoledger.mobile.ui.design.EchoButton(
            "Use PIN",
            onUnlock,
            Modifier.padding(top = Space.s3),
            kind = com.echoledger.mobile.ui.design.ButtonKind.Text
        )
    }
}

/** The app's mark: a sound wave on brand indigo (the same drawing as the launcher icon). */
@Composable
fun AppMark(size: androidx.compose.ui.unit.Dp, modifier: Modifier = Modifier) {
    Box(
        modifier.size(size).clip(RoundedCornerShape(size * 0.28f)).background(BrandIndigo),
        contentAlignment = Alignment.Center
    ) {
        Icon(
            androidx.compose.ui.res.painterResource(com.echoledger.mobile.R.drawable.ic_mark),
            contentDescription = null,
            tint = Color.White,
            modifier = Modifier.size(size * 0.6f)
        )
    }
}
