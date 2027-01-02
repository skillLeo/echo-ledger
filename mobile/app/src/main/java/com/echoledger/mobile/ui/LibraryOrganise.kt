package com.echoledger.mobile.ui

import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.material.icons.rounded.PushPin
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.InputChip
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.echoledger.mobile.core.Organise
import com.echoledger.mobile.core.SmartView
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.ui.design.OutlinedTextField
import com.echoledger.mobile.ui.design.TextButton
import kotlinx.coroutines.launch

/** Client folder chips with "No project" and a field to create a new folder. */
@Composable
private fun FolderChooser(
    title: String,
    folders: List<ClientDto>,
    selected: String?,
    onPick: (String?) -> Unit,
    onCreate: (String) -> Unit
) {
    var creating by remember { mutableStateOf(false) }
    var name by remember { mutableStateOf("") }
    Text(title, color = Brand.Muted, fontSize = 12.sp)
    FlowRow(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
        FilterChip(selected = selected == null, onClick = { onPick(null) }, label = { Text("No project") })
        folders.forEach { c ->
            FilterChip(selected = selected == c.id, onClick = {
                onPick(c.id)
            }, label = { Text("${Organise.badge(c.name, c.avatar)} · ${c.name}") })
        }
        FilterChip(selected = creating, onClick = { creating = !creating }, label = { Text("New project…") })
    }
    if (creating) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            OutlinedTextField(name, {
                name = it.take(120)
            }, label = { Text("Project name") }, singleLine = true, modifier = Modifier.weight(1f))
            TextButton(enabled = name.isNotBlank(), onClick = {
                onCreate(name.trim())
                name = ""
                creating = false
            }) { Text("Create") }
        }
    }
}

/** Pin, client folder and labels of the open recording. */
@Composable
fun OrganiseSection(
    item: LibraryItem,
    folders: List<ClientDto>,
    knownLabels: List<String>,
    onPin: (Boolean) -> Unit,
    onMove: (String?) -> Unit,
    onCreateClient: (String) -> Unit,
    onLabels: (List<String>) -> Unit,
    onKeep: (Boolean) -> Unit = {}
) {
    var label by remember { mutableStateOf("") }
    SectionCard {
        // P-112: when they don't fit beside it (a small phone, large text), Keep forever and Pin go under the title together,
        // and the title keeps its word whole.
        FlowRow(itemVerticalAlignment = Alignment.CenterVertically) {
            Text("Organise", fontWeight = FontWeight.SemiBold)
            Spacer(Modifier.weight(1f))
            Row(verticalAlignment = Alignment.CenterVertically) {
                TextButton(
                    onClick = { onKeep(!item.keep) },
                    modifier = Modifier.semantics {
                        contentDescription =
                            if (item.keep) "Stop keeping" else "Keep forever"
                    }
                ) {
                    Text(if (item.keep) "Kept forever" else "Keep forever", color = if (item.keep) Brand.Success else Brand.Muted)
                }
                TextButton(
                    onClick = { onPin(!item.pinned) },
                    modifier = Modifier.semantics {
                        contentDescription =
                            if (item.pinned) "Unpin" else "Pin"
                    }
                ) {
                    Icon(
                        androidx.compose.material.icons.Icons.Rounded.PushPin,
                        contentDescription = null,
                        tint = if (item.pinned) Brand.Warning else Brand.Muted,
                        modifier = Modifier.size(16.dp)
                    )
                    Spacer(Modifier.width(4.dp))
                    Text(if (item.pinned) "Pinned" else "Pin", color = if (item.pinned) Brand.Warning else Brand.Muted)
                }
            }
        }
        FolderChooser("Folder", folders, item.client?.id, onMove, onCreateClient)
        Text("Labels", color = Brand.Muted, fontSize = 12.sp)
        FlowRow(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
            item.labels.forEach { l ->
                InputChip(
                    selected = false,
                    onClick = { onLabels(item.labels - l) },
                    label = { Text("$l  ×") },
                    modifier = Modifier.semantics { contentDescription = "Remove label $l" }
                )
            }
        }
        val suggestions = knownLabels.filter { k ->
            item.labels.none { it.equals(k, true) } &&
                (label.isBlank() || k.contains(label.trim(), true))
        }.take(6)
        if (suggestions.isNotEmpty()) {
            FlowRow(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                suggestions.forEach { s ->
                    FilterChip(selected = false, onClick = { Organise.withLabel(item.labels, s)?.let(onLabels) }, label = { Text("+ $s") })
                }
            }
        }
        Row(verticalAlignment = Alignment.CenterVertically) {
            OutlinedTextField(label, {
                label = it.take(Organise.MAX_LABEL_CHARS)
            }, label = { Text("Add a label") }, singleLine = true, modifier = Modifier.weight(1f))
            TextButton(enabled = Organise.withLabel(item.labels, label) != null, onClick = {
                Organise.withLabel(item.labels, label)?.let(onLabels)
                label = ""
            }) { Text("Add") }
        }
    }
}

/**
 * "erased in 5 hours" until the recording's Trash time ends. From two days on in days (nobody counts 165 hours), as a calendar
 * counts them, so that they name the day on which it really goes: "erased in 7 days".
 */
fun eraseIn(eraseAt: String?, now: java.time.Instant = java.time.Instant.now()): String {
    val at = eraseAt?.let { runCatching { java.time.OffsetDateTime.parse(it).toInstant() }.getOrNull() } ?: return "erased soon"
    val hours = java.time.Duration.between(now, at).toHours()
    if (hours >= 48) {
        fun day(time: java.time.Instant) = time.atZone(com.echoledger.mobile.util.AppClock.zone()).toLocalDate()
        return "erased in ${java.time.temporal.ChronoUnit.DAYS.between(day(now), day(at))} days"
    }
    return if (hours >= 1) "erased in $hours hour${if (hours == 1L) "" else "s"}" else "erased soon"
}

/**
 * Trash (B17): the undo bin with Restore, and Delete now after a second tap; it keeps recordings for
 * [keepHours], the server's `trash.keep_hours`.
 */
@Composable
fun BinSection(
    load: suspend () -> Result<List<com.echoledger.mobile.data.BinItemDto>>,
    restore: suspend (String) -> Boolean,
    erase: suspend (String) -> Boolean,
    onClose: () -> Unit,
    keepHours: Int = com.echoledger.mobile.data.TrashConfig.DEFAULT_HOURS
) {
    val keep = com.echoledger.mobile.ui.v2.library.keepWords(androidx.compose.ui.platform.LocalContext.current.resources, keepHours)
    var items by remember { mutableStateOf<List<com.echoledger.mobile.data.BinItemDto>?>(null) }
    // A bin the server could not give is not an empty one (the UX audit): it says so, with Try again.
    var failed by remember { mutableStateOf(false) }
    var confirming by remember { mutableStateOf<String?>(null) }
    val scope = androidx.compose.runtime.rememberCoroutineScope()
    suspend fun reload() {
        load().onSuccess { items = it }
        failed = items == null
    }
    androidx.compose.runtime.LaunchedEffect(Unit) { reload() }
    SectionCard(Modifier.fillMaxWidth().semantics { contentDescription = "Trash" }) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text("Trash", fontWeight = FontWeight.SemiBold, modifier = Modifier.weight(1f))
            TextButton(onClick = onClose) { Text("Close") }
        }
        Text(
            androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_trash_keeps, keep),
            color = Brand.Muted,
            fontSize = 12.sp
        )
        val list = items
        when {
            failed -> Row(verticalAlignment = Alignment.CenterVertically) {
                Text(
                    "Couldn't load Trash. Check the internet connection.",
                    color = Brand.Muted,
                    fontSize = 12.sp,
                    modifier = Modifier.weight(1f)
                )
                TextButton(onClick = {
                    failed = false
                    scope.launch { reload() }
                }) { Text("Try again") }
            }

            list == null -> Text("Loading…", color = Brand.Muted, fontSize = 12.sp)

            list.isEmpty() -> Text(
                androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.trash_nothing_deleted, keep),
                color = Brand.Muted,
                fontSize = 12.sp
            )

            else -> list.forEach { b ->
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Column(Modifier.weight(1f)) {
                        Text(b.title)
                        Text(listOfNotNull(b.client?.name, eraseIn(b.eraseAt)).joinToString(" · "), color = Brand.Muted, fontSize = 12.sp)
                    }
                    TextButton(onClick = { scope.launch { if (restore(b.id)) reload() } }) { Text("Restore") }
                    if (confirming == b.id) {
                        TextButton(onClick = {
                            confirming = null
                            scope.launch { if (erase(b.id)) reload() }
                        }) { Text("Erase now", color = Brand.Danger) }
                    } else {
                        TextButton(onClick = { confirming = b.id }) { Text("Delete now", color = Brand.Danger) }
                    }
                }
            }
        }
    }
}
