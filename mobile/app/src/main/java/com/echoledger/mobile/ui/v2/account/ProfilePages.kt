package com.echoledger.mobile.ui.v2.account

import android.content.Context
import android.net.Uri
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.annotation.StringRes
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.KeyboardType
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import com.echoledger.mobile.R
import com.echoledger.mobile.account.AccountFormat
import com.echoledger.mobile.account.AccountProblem
import com.echoledger.mobile.account.AccountResult
import com.echoledger.mobile.account.AvatarCache
import com.echoledger.mobile.account.AvatarEncoder
import com.echoledger.mobile.account.EmailChange
import com.echoledger.mobile.account.FieldCode
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.AccountDto
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoRadio
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoStatus
import com.echoledger.mobile.ui.v2.components.EchoStatusKind
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.components.PhotoAnswer
import com.echoledger.mobile.ui.v2.components.rememberPhotoCamera
import com.echoledger.mobile.ui.v2.settings.focusedIf
import com.echoledger.mobile.ui.v2.settings.highlightedIf
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import java.io.File
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/**
 * The camera app's photo for the profile (cache/camera/profile.jpg): deleted before each launch
 * ([rememberPhotoCamera]), and after the camera answers, taken or not.
 */
object CameraPhoto {
    /** The photo's bytes when [taken] (null otherwise, or when it can't be read); the file is gone either way. */
    fun taken(photo: File, taken: Boolean): ByteArray? = try {
        if (taken) runCatching { photo.readBytes() }.getOrNull() else null
    } finally {
        photo.delete()
    }
}

/** The person key the own picture is kept under: the id in its address, else "me". */
fun ownAvatarKey(account: AccountDto): String = AvatarCache.personOf(account.avatarUrl, "me")

/**
 * Profile: the name (`PATCH /api/account`), the picture (chosen or taken, made on the phone into a JPEG without its
 * EXIF, `POST /api/account/avatar`; Remove picture, `DELETE`) and the email, which opens its own page.
 */
@Composable
fun ProfilePage(
    account: AccountDto,
    onChanged: (AccountDto) -> Unit,
    onEmail: () -> Unit,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    /** A search opened "profile.name" or "profile.photo": that part is lit. */
    highlight: String? = null,
    /** Back from Email came here: its row is focused again. */
    emailFocused: Boolean = false,
    /** The plan, for a team workspace's name, role and seats when the account doesn't say. */
    plan: PlanState? = null,
    /** Asks whether the person is a man or a woman, for Arabic and Urdu. */
    forms: Boolean = false
) {
    val context = LocalContext.current
    val res = context.resources
    val actions = accountActions()
    val say = rememberSay()
    val scope = rememberCoroutineScope()
    var name by rememberSaveable(account.name) { mutableStateOf(account.name.orEmpty()) }
    var savingName by remember { mutableStateOf(false) }
    var nameProblem by remember { mutableStateOf<AccountProblem?>(null) }
    var picturing by remember { mutableStateOf(false) }
    var pictureProblem by remember { mutableStateOf<String?>(null) }
    val nameSaved = stringResource(R.string.v2_acct_name_saved)
    val pictureSaved = stringResource(R.string.v2_acct_picture_saved)
    val pictureRemoved = stringResource(R.string.v2_acct_picture_removed)

    fun upload(bytes: ByteArray?) {
        if (bytes == null) return
        picturing = true
        pictureProblem = null
        scope.launch {
            when (val made = withContext(Dispatchers.Default) { AvatarEncoder.encode(bytes) }) {
                AvatarEncoder.Outcome.Unreadable -> pictureProblem = res.getString(R.string.v2_acct_picture_unreadable)

                AvatarEncoder.Outcome.TooSmall -> pictureProblem = res.getString(R.string.v2_acct_picture_too_small)

                is AvatarEncoder.Outcome.Ready -> when (val r = actions.uploadAvatar(made.jpeg)) {
                    is AccountResult.Done -> {
                        val now = account.copy(avatarUrl = r.value.avatarUrl, avatarVersion = r.value.avatarVersion)
                        val origin = actions.origin()
                        val version = r.value.avatarVersion
                        if (origin != null && version != null) {
                            withContext(Dispatchers.IO) { AvatarCache.of(context, origin).put(ownAvatarKey(now), version, made.jpeg) }
                        }
                        onChanged(now)
                        say(pictureSaved)
                    }

                    is AccountResult.Failed -> pictureProblem = AccountWords.problem(res, r.problem)
                }
            }
            picturing = false
        }
    }

    val picker = rememberLauncherForActivityResult(ActivityResultContracts.PickVisualMedia()) { uri ->
        uri?.let { scope.launch { upload(withContext(Dispatchers.IO) { readPicture(context, it) }) } }
    }
    val photo = remember { File(context.cacheDir, "camera/profile.jpg") }
    val take = stringResource(R.string.v2_acct_picture_take)
    val takePhoto = rememberPhotoCamera { file, answer ->
        pictureProblem = answer.words(res, take)
        scope.launch {
            val bytes = withContext(Dispatchers.IO) { CameraPhoto.taken(file, answer == PhotoAnswer.Taken) }
            upload(bytes)
        }
    }

    AccountPage(stringResource(R.string.v2_acct_profile), onBack, modifier, id = "profile") {
        FormColumn(Modifier.highlightedIf(highlight == "profile.photo")) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)) {
                AccountAvatar(
                    account.name ?: account.email,
                    account.avatarUrl,
                    account.avatarVersion,
                    ownAvatarKey(account),
                    size = EchoTokens.Space.s64,
                    description = (account.name ?: account.email)?.let { stringResource(R.string.v2_acct_picture_of, it) }
                )
                HelpLine(stringResource(R.string.v2_acct_picture_help), Modifier.weight(1f))
            }
            EchoButton(
                stringResource(R.string.v2_acct_picture_choose),
                {
                    picker.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly))
                },
                Modifier.fillMaxWidth(),
                kind = EchoButtonKind.Secondary,
                loading = picturing,
                loadingText = stringResource(
                    R.string.v2_acct_picture_saving
                )
            )
            EchoButton(take, { takePhoto(photo) }, Modifier.fillMaxWidth(), kind = EchoButtonKind.Secondary, enabled = !picturing)
            if (account.avatarVersion != null) {
                EchoButton(stringResource(R.string.v2_acct_picture_remove), {
                    picturing = true
                    scope.launch {
                        when (val r = actions.removeAvatar()) {
                            is AccountResult.Done -> {
                                actions.origin()?.let { origin ->
                                    withContext(Dispatchers.IO) { AvatarCache.of(context, origin).forget(ownAvatarKey(account)) }
                                }
                                onChanged(account.copy(avatarUrl = null, avatarVersion = null))
                                say(pictureRemoved)
                            }

                            is AccountResult.Failed -> pictureProblem = AccountWords.problem(res, r.problem)
                        }
                        picturing = false
                    }
                }, kind = EchoButtonKind.Quiet, enabled = !picturing)
            }
            pictureProblem?.let { EchoBanner(it, EchoBannerKind.Error, Modifier.semantics { liveRegion = LiveRegionMode.Polite }) }
        }
        // The field's own label names it: no heading saying "Name" over it too.
        FormColumn(Modifier.padding(top = EchoTokens.Space.s16).highlightedIf(highlight == "profile.name")) {
            EchoTextField(
                name,
                {
                    name = it.take(120)
                    nameProblem = null
                },
                label = stringResource(R.string.v2_acct_name),
                supportingText = stringResource(R.string.v2_acct_name_help),
                error = AccountWords.forField(res, nameProblem, "name")
            )
            ProblemBanner(nameProblem?.takeIf { AccountWords.forField(res, it, "name") == null })
            EchoButton(stringResource(R.string.v2_acct_save), {
                savingName = true
                scope.launch {
                    when (val r = actions.rename(name)) {
                        is AccountResult.Done -> {
                            onChanged(r.value)
                            say(nameSaved)
                        }

                        is AccountResult.Failed -> nameProblem = r.problem
                    }
                    savingName = false
                }
            }, Modifier.fillMaxWidth(), enabled = name.isNotBlank() && name.trim() != account.name.orEmpty(), loading = savingName)
        }
        EchoSectionHeader(stringResource(R.string.v2_acct_email))
        EchoGroupCard {
            EchoSettingRow(
                AccountFormat.email(account.email.orEmpty()),
                Modifier.focusedIf(emailFocused),
                value = account.pendingEmail?.let { stringResource(R.string.v2_acct_email_waiting_value) },
                subtitle = stringResource(R.string.v2_acct_email_change),
                trailing = if (account.emailVerified) {
                    null
                } else {
                    { EchoStatus(stringResource(R.string.v2_acct_not_verified), EchoStatusKind.Warning) }
                },
                onClick = onEmail
            )
        }
        if (forms) ManOrWomanRow(account, onChanged, Modifier.highlightedIf(highlight == "profile.spoken_to_as"))
        // The team workspace and the day the account began, as on the computer: facts, not settings, so no taps.
        val workspace = ProfileFacts.workspaceLine(res, account, plan)
        val since = ProfileFacts.since(account, screenLocale())
        if (workspace != null || since != null) {
            EchoGroupCard {
                workspace?.let { EchoSettingRow(stringResource(R.string.v2_acct_workspace), value = it) }
                since?.let { EchoSettingRow(stringResource(R.string.v2_acct_since), value = it) }
            }
        }
    }
}

@StringRes
private fun formWord(form: String?): Int = when (form) {
    "him" -> R.string.v2_acct_form_him
    "her" -> R.string.v2_acct_form_her
    else -> R.string.v2_acct_form_none
}

/** A man, a woman, or not said: Arabic and Urdu have other words for each. Nobody but the person says it. */
@Composable
private fun ManOrWomanRow(account: AccountDto, onChanged: (AccountDto) -> Unit, modifier: Modifier = Modifier) {
    val res = LocalContext.current.resources
    val actions = accountActions()
    val say = rememberSay()
    val scope = rememberCoroutineScope()
    var open by rememberSaveable { mutableStateOf(false) }
    var saving by remember { mutableStateOf(false) }
    EchoGroupCard(modifier) {
        EchoSettingRow(
            stringResource(R.string.v2_acct_form),
            value = stringResource(formWord(account.spokenToAs)),
            subtitle = stringResource(R.string.v2_acct_form_why),
            onClick = { open = true }
        )
    }
    if (!open) return
    EchoBottomSheet(onDismiss = { open = false }, title = stringResource(R.string.v2_acct_form)) {
        Column(Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile)) {
            listOf("him", "her", null).forEach { form ->
                EchoRadio(form == account.spokenToAs, {
                    open = false
                    if (form != account.spokenToAs && !saving) {
                        saving = true
                        scope.launch {
                            when (val r = actions.sayForm(form)) {
                                is AccountResult.Done -> onChanged(r.value)
                                is AccountResult.Failed -> say(AccountWords.problem(res, r.problem))
                            }
                            saving = false
                        }
                    }
                }, stringResource(formWord(form)))
            }
        }
    }
}

/** The picked picture's bytes, at most 40 MB read (a picture that big is refused anyway). */
private fun readPicture(context: Context, uri: Uri): ByteArray? = runCatching {
    context.contentResolver.openInputStream(uri)?.use { input ->
        val out = java.io.ByteArrayOutputStream()
        val buffer = ByteArray(64 * 1024)
        var total = 0
        while (true) {
            val n = input.read(buffer)
            if (n < 0) break
            total += n
            if (total > 40 * 1024 * 1024) return@use null
            out.write(buffer, 0, n)
        }
        out.toByteArray()
    }
}.getOrNull()

/** What the email form says about an address before anything is sent (the server checks again). */
fun emailFieldCodes(text: String, now: String?): List<FieldCode> = when {
    text.isBlank() -> emptyList()
    !EmailChange.looksLikeEmail(text) -> listOf(FieldCode("invalid_email"))
    EmailChange.sameAsNow(text, now) -> listOf(FieldCode("same_as_now"))
    else -> emptyList()
}

/**
 * Email: the new address (checked here first), the proof, then "Check your new address" with the 6-digit code. While
 * that screen is open it reads the account every 10 s (and on coming back) until nothing waits, as a link opened in
 * a browser confirms the change too. Cancel the change is `DELETE /api/account/email`.
 */
@Composable
fun EmailPage(
    account: AccountDto,
    proof: ProofAccount,
    onChanged: (AccountDto) -> Unit,
    onBack: () -> Unit,
    modifier: Modifier = Modifier
) {
    val res = LocalContext.current.resources
    val actions = accountActions()
    val say = rememberSay()
    var email by rememberSaveable { mutableStateOf("") }
    var asking by remember { mutableStateOf(false) }
    var problem by remember { mutableStateOf<AccountProblem?>(null) }
    var checked by remember { mutableStateOf(false) }
    val pending = account.pendingEmail
    AccountPage(stringResource(if (pending != null) R.string.v2_acct_email_check_title else R.string.v2_acct_email), onBack, modifier) {
        if (pending != null) {
            CheckNewAddress(account, onChanged, say)
            return@AccountPage
        }
        FormColumn {
            account.email?.let {
                Text(
                    stringResource(R.string.v2_acct_email_now, AccountFormat.ltr(it)),
                    style = EchoV2.type.body,
                    color = EchoV2.colors.textPrimary
                )
            }
            HelpLine(stringResource(R.string.v2_acct_email_help))
            val local = if (checked) emailFieldCodes(email, account.email) else emptyList()
            EchoTextField(
                email,
                {
                    email = it.trim().take(254)
                    problem = null
                    checked = false
                },
                label = stringResource(R.string.v2_acct_email_new),
                error = AccountWords.fields(res, local) ?: AccountWords.forField(res, problem, "email"),
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Email)
            )
            ProblemBanner(problem?.takeIf { AccountWords.forField(res, it, "email") == null })
            EchoButton(stringResource(R.string.v2_acct_continue), {
                checked = true
                if (emailFieldCodes(email, account.email).isEmpty()) asking = true
            }, Modifier.fillMaxWidth(), enabled = email.isNotBlank())
        }
    }
    if (asking) {
        ProofSheet(
            account = proof,
            confirmLabel = stringResource(R.string.v2_acct_continue),
            send = { p ->
                when (val r = actions.startEmailChange(email, p)) {
                    is AccountResult.Done -> {
                        onChanged(
                            account.copy(
                                pendingEmail = r.value.pendingEmail ?: email,
                                pendingEmailExpiresAt = r.value.pendingEmailExpiresAt
                            )
                        )
                        null
                    }

                    // The address's own problems (and the lock) belong on the page, not the proof.
                    is AccountResult.Failed -> when (r.problem) {
                        is AccountProblem.Fields, AccountProblem.EmailTaken, is AccountProblem.EmailLocked -> {
                            problem = r.problem
                            null
                        }

                        else -> r.problem
                    }
                }
            },
            onDone = { asking = false },
            onDismiss = { asking = false }
        )
    }
}

/** "Check your new address": the code, Confirm, Cancel the change, and the reading every 10 s. */
@Composable
private fun CheckNewAddress(account: AccountDto, onChanged: (AccountDto) -> Unit, say: (String) -> Unit) {
    val res = LocalContext.current.resources
    val locale = res.configuration.locales[0]
    val actions = accountActions()
    val scope = rememberCoroutineScope()
    var code by remember { mutableStateOf("") }
    var working by remember { mutableStateOf(false) }
    var problem by remember { mutableStateOf<AccountProblem?>(null) }
    var looked by remember { mutableStateOf(0) }
    val pending = account.pendingEmail ?: return
    val cancelled = stringResource(R.string.v2_acct_email_cancelled)

    fun finish(now: AccountDto) {
        onChanged(now)
        say(
            if (now.email != account.email &&
                now.email != null
            ) {
                res.getString(R.string.v2_acct_email_done, AccountFormat.ltr(now.email))
            } else {
                cancelled
            }
        )
    }
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { looked++ }
    LaunchedEffect(pending, looked) {
        while (true) {
            val now = actions.account().valueOrNull
            if (EmailChange.finished(now)) {
                finish(now!!)
                return@LaunchedEffect
            }
            delay(EmailChange.POLL_MS)
        }
    }
    FormColumn {
        Text(
            stringResource(R.string.v2_acct_email_check_body, AccountFormat.ltr(pending)),
            style = EchoV2.type.body,
            color = EchoV2.colors.textPrimary,
            modifier = Modifier.padding(vertical = EchoTokens.Space.s4)
        )
        AccountFormat.dayAndTime(account.pendingEmailExpiresAt, locale ?: java.util.Locale.getDefault())?.let {
            HelpLine(stringResource(R.string.v2_acct_email_until, AccountFormat.ltr(it)))
        }
        EchoTextField(
            code,
            {
                code = it.filter(Char::isDigit).take(6)
                problem = null
            },
            label = stringResource(R.string.v2_acct_email_code),
            error = problem?.takeIf {
                it == AccountProblem.InvalidCode || it == AccountProblem.Expired
            }?.let { AccountWords.problem(res, it) },
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.NumberPassword)
        )
        ProblemBanner(problem?.takeIf { it != AccountProblem.InvalidCode && it != AccountProblem.Expired })
        EchoButton(stringResource(R.string.v2_acct_email_confirm), {
            working = true
            scope.launch {
                when (val r = actions.confirmEmailChange(code)) {
                    is AccountResult.Done -> finish(r.value)
                    is AccountResult.Failed -> problem = r.problem
                }
                working = false
            }
        }, Modifier.fillMaxWidth(), enabled = code.length == 6, loading = working)
        EchoButton(stringResource(R.string.v2_acct_email_cancel), {
            working = true
            scope.launch {
                when (val r = actions.cancelEmailChange()) {
                    is AccountResult.Done -> finish(account.copy(pendingEmail = null, pendingEmailExpiresAt = null))
                    is AccountResult.Failed -> problem = r.problem
                }
                working = false
            }
        }, kind = EchoButtonKind.Quiet, enabled = !working)
        HelpLine(stringResource(R.string.v2_acct_email_watching))
    }
}
