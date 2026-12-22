package com.echoledger.mobile.ui.v2.assistant

import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.Notes
import androidx.compose.material.icons.outlined.AttachFile
import androidx.compose.material.icons.outlined.BusinessCenter
import androidx.compose.material.icons.outlined.ContentPaste
import androidx.compose.material.icons.outlined.Description
import androidx.compose.material.icons.outlined.Forum
import androidx.compose.material.icons.outlined.Groups
import androidx.compose.material.icons.outlined.Image
import androidx.compose.material.icons.outlined.Lightbulb
import androidx.compose.material.icons.outlined.PersonAddAlt
import androidx.compose.material.icons.outlined.PhotoCamera
import androidx.compose.material.icons.outlined.RecordVoiceOver
import androidx.compose.material.icons.outlined.Replay
import androidx.compose.material.icons.outlined.Schedule
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalContext
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.ui.v2.components.EchoIcons
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow

/**
 * The server's flags for Call Assistant's new pages (V23-24): `ca_prep_v2` puts the hub and Get ready on the Assistant
 * tab; `ca_tiers` shows the plan's tiers (Light, Standard, Best) under the boxes and on the plan pages. Off until the
 * server says on.
 */
object AssistantFlags {
    const val PREP_V2 = "ca_prep_v2"
    const val TIERS = "ca_tiers"

    /** Whether the server turned [key] on for this person (the settings as last read). */
    @Composable
    fun on(key: String): Boolean {
        val settings by settingsFlow().collectAsState()
        return settings?.uiFlags?.get(key) == true
    }

    @Composable
    fun tiers(): Boolean = on(TIERS)

    @Composable
    fun prepV2(): Boolean = on(PREP_V2)

    @Composable
    private fun settingsFlow(): StateFlow<AppSettings?> {
        val app = LocalContext.current.applicationContext as? EchoLedgerApp
        return remember(app) { app?.let { runCatching { it.graph }.getOrNull() }?.liveSettings ?: MutableStateFlow(null) }
    }
}

/** The Assistant page's icons, from the one outlined family ([EchoIcons]). */
internal object AssistantIcons {
    val Interview: ImageVector get() = Icons.Outlined.BusinessCenter
    val Client: ImageVector get() = Icons.Outlined.Groups
    val Practice: ImageVector get() = Icons.Outlined.RecordVoiceOver
    val NewClient: ImageVector get() = Icons.Outlined.PersonAddAlt
    val General: ImageVector get() = Icons.Outlined.Forum
    val Attach: ImageVector get() = Icons.Outlined.AttachFile
    val File: ImageVector get() = Icons.Outlined.Description
    val Photo: ImageVector get() = Icons.Outlined.Image
    val Camera: ImageVector get() = Icons.Outlined.PhotoCamera
    val Paste: ImageVector get() = Icons.Outlined.ContentPaste
    val Text: ImageVector get() = Icons.AutoMirrored.Outlined.Notes
    val Clock: ImageVector get() = Icons.Outlined.Schedule
    val Hint: ImageVector get() = Icons.Outlined.Lightbulb
    val Repeat: ImageVector get() = Icons.Outlined.Replay

    fun of(kind: CallKind): ImageVector = when (kind) {
        CallKind.Interview -> Interview
        CallKind.Client -> Client
        CallKind.Practice -> Practice
        CallKind.NewClient -> NewClient
        CallKind.General -> General
    }

    fun of(look: PrepRules.Look): ImageVector = when (look) {
        PrepRules.Look.File -> File
        PrepRules.Look.Photo -> Photo
        PrepRules.Look.Voice -> EchoIcons.VoiceNote
        PrepRules.Look.Cv -> File
        PrepRules.Look.Project -> EchoIcons.Projects
        PrepRules.Look.Text -> Text
    }
}
