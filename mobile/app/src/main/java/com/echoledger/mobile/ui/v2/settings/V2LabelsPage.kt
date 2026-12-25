package com.echoledger.mobile.ui.v2.settings

import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.launch

/** Settings › Labels' page: one of its own under no goal, as the computer's Labels page after Appearance. */
const val LABELS_PAGE = "labels"

/** Settings offers Labels while labels_v2 is on (contract 2.0.0-ce) and someone is signed in: the labels are the account's. */
fun labelsOffered(settings: AppSettings, signedIn: Boolean): Boolean = signedIn && settings.uiFlags[UiFlags.LABELS_V2] == true

/** The root's Labels row, right after Appearance as on the computer; it opens [LabelsPage]. */
@Composable
internal fun LabelsRow(onOpen: () -> Unit) = EchoSettingRow(
    stringResource(R.string.v2_set_page_labels),
    subtitle = stringResource(R.string.v2_lb_restore),
    icon = EchoIcons.Label,
    onClick = onOpen
)

/**
 * Settings › Labels (labels_v2), as the computer's: Restore default labels adds Urgent, Pending, In progress, Follow up
 * and Done where the person has no label of that name (`POST /api/lists/defaults`). Nothing is asked first, as the
 * labels they have stay as they are; a toast then says how many suggested labels were added, or that every one was
 * there already. [restore] gives the keys added, or null when it failed: the view model has said why (a toast too).
 * The labels themselves are edited from the Library's title menu.
 */
@Composable
fun LabelsPage(restore: suspend () -> List<String>?, onBack: () -> Unit, modifier: Modifier = Modifier) {
    val res = LocalContext.current.resources
    val toasts = LocalEchoToasts.current
    val scope = rememberCoroutineScope()
    var busy by remember { mutableStateOf(false) }
    val restoreNow: () -> Unit = {
        busy = true
        scope.launch {
            val added = try {
                restore()
            } finally {
                busy = false
            }
            if (added != null) {
                toasts.show(
                    if (added.isEmpty()) {
                        res.getString(R.string.v2_lb_restore_none)
                    } else {
                        res.getQuantityString(R.plurals.v2_lb_restore_added, added.size, added.size)
                    }
                )
            }
        }
    }
    SettingsPageFrame(stringResource(R.string.v2_set_page_labels), onBack, modifier, id = LABELS_PAGE) {
        EchoGroupCard(Modifier.padding(top = EchoTokens.Space.s16)) {
            // While it adds, the row says so and a second tap does nothing.
            EchoSettingRow(
                stringResource(R.string.v2_lb_restore),
                value = stringResource(R.string.v2_lb_adding).takeIf { busy },
                icon = EchoIcons.Refresh,
                onClick = restoreNow.takeUnless { busy }
            )
        }
        Text(
            stringResource(R.string.v2_lb_restore_note),
            style = EchoV2.type.meta,
            color = EchoV2.colors.textSecondary,
            modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
        )
    }
}
