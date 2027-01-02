package com.echoledger.mobile.ui.v2.storage

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Icon
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.ProgressBarRangeInfo
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.progressBarRangeInfo
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.FreeUpDto
import com.echoledger.mobile.data.FreeUpItemDto
import com.echoledger.mobile.data.SoundKept
import com.echoledger.mobile.data.StorageInfoDto
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCheckbox
import com.echoledger.mobile.ui.v2.components.EchoDivider
import com.echoledger.mobile.ui.v2.components.EchoEmptyState
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSelect
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoSkeletonBlock
import com.echoledger.mobile.ui.v2.components.LocalPageMargin
import com.echoledger.mobile.ui.v2.shell.VmMessages
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** "1.8 GB of 2 GB used", or "1.8 GB used" with unlimited storage. */
@Composable
fun usedWords(info: StorageInfoDto): String {
    val total = info.totalBytes
    return if (total == null) {
        stringResource(R.string.sto_used, StorageRules.size(info.usedBytes))
    } else {
        stringResource(R.string.sto_used_of, StorageRules.size(info.usedBytes), StorageRules.size(total))
    }
}

/** "about 14 hours of calls left" (null when the server can't say, or the storage is unlimited). */
@Composable
fun hoursWords(info: StorageInfoDto): String? {
    if (info.unlimited) return null
    val hours = StorageRules.hoursShown(StorageRules.Level.of(info.level), info.hoursLeft) ?: return null
    return if (hours < 1) stringResource(R.string.sto_under_an_hour) else pluralStringResource(R.plurals.sto_hours_left, hours, hours)
}

/** Get more storage (add-ons allowed on the plan) or Upgrade. */
@Composable
fun getMoreWords(info: StorageInfoDto?): String = stringResource(
    if (StorageRules.getMore(info?.addonsAllowed == true) ==
        StorageRules.GetMore.ADD_STORAGE
    ) {
        R.string.sto_get_more
    } else {
        R.string.sto_upgrade
    }
)

/** The banner's sentence for [banner]. */
@Composable
fun bannerWords(banner: StorageRules.Banner, info: StorageInfoDto): String = when (banner) {
    // The safety net off (full_device_days 0): calls aren't recorded at all until there's space.
    StorageRules.Banner.FULL -> stringResource(if (info.fullDeviceDays > 0) R.string.sto_banner_full else R.string.sto_banner_full_off)

    else -> stringResource(
        R.string.sto_banner_almost,
        StorageRules.size(info.usedBytes),
        StorageRules.size(info.totalBytes ?: info.usedBytes)
    )
}

/**
 * The storage banner under a main screen's header: warning on the warning fill (closable for a day), urgent and full on
 * the danger fill (not closable). The storage mark in the same ink, the sentence, then Free up space and Get more storage
 * (or Upgrade). Plain, as a system banner: no coloured tile, no edge.
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun StorageBanner(
    banner: StorageRules.Banner,
    text: String,
    getMoreLabel: String,
    onFreeUp: () -> Unit,
    onGetMore: () -> Unit,
    modifier: Modifier = Modifier,
    onClose: (() -> Unit)? = null
) {
    if (banner == StorageRules.Banner.NONE) return
    val c = EchoV2.colors
    val (fill, ink) = if (banner == StorageRules.Banner.WARNING) c.warningSoft to c.warning else c.dangerSoft to c.danger
    Surface(
        modifier = modifier.fillMaxWidth().semantics { liveRegion = LiveRegionMode.Polite },
        shape = RoundedCornerShape(EchoTokens.Phone.cardRadius),
        color = fill,
        contentColor = c.textPrimary,
        border = BorderStroke(EchoTokens.Border.hairline, c.borderDefault)
    ) {
        // Without the close button the words need the same gap at the end as at the start.
        val end = if (onClose != null) EchoTokens.Space.s4 else EchoTokens.Space.s12
        Column(Modifier.padding(start = EchoTokens.Space.s12, end = end, top = EchoTokens.Space.s4)) {
            Row(verticalAlignment = Alignment.Top, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
                Icon(
                    EchoIcons.Storage,
                    null,
                    Modifier.padding(top = EchoTokens.Space.s8).size(EchoTokens.Icon.md),
                    tint = ink
                )
                Text(
                    text,
                    style = EchoV2.type.meta,
                    modifier = Modifier.weight(1f).padding(vertical = EchoTokens.Space.s8)
                )
                if (onClose != null) EchoIconButton(EchoIcons.Close, stringResource(R.string.sto_banner_hide), onClose)
            }
            FlowRow(
                Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4, Alignment.End)
            ) {
                EchoButton(stringResource(R.string.sto_free_up), onFreeUp, kind = EchoButtonKind.Quiet)
                EchoButton(getMoreLabel, onGetMore, kind = EchoButtonKind.Quiet)
            }
        }
    }
}

/** [StorageBanner] as it sits under a main screen's header: at the page margin, with the gap before the page. */
@Composable
fun HeaderStorageBanner(
    banner: StorageRules.Banner,
    info: StorageInfoDto,
    onFreeUp: () -> Unit,
    onGetMore: () -> Unit,
    onClose: (() -> Unit)?
) = StorageBanner(
    banner,
    bannerWords(banner, info),
    getMoreWords(info),
    onFreeUp,
    onGetMore,
    Modifier.padding(horizontal = LocalPageMargin.current).padding(bottom = EchoTokens.Space.s8),
    onClose
)

/** The "Storage full" sheet's body (once a day at full): what happens to new recordings, and the two ways out. */
@Composable
fun StorageFullBody(
    getMoreLabel: String,
    onFreeUp: () -> Unit,
    onGetMore: () -> Unit,
    onNotNow: () -> Unit,
    /** The plan keeps new recordings on the phone while full; false: calls aren't recorded until there's space. */
    safetyNet: Boolean = true
) {
    val margin = EchoTokens.Layout.pagePaddingMobile
    Column(
        Modifier.fillMaxWidth().padding(horizontal = margin),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Text(
            stringResource(if (safetyNet) R.string.sto_full_body else R.string.sto_full_body_off),
            style = EchoV2.type.body,
            color = EchoV2.colors.textSecondary,
            modifier = Modifier.padding(bottom = EchoTokens.Space.s16)
        )
        EchoButton(stringResource(R.string.sto_free_up), onFreeUp, Modifier.fillMaxWidth())
        EchoButton(getMoreLabel, onGetMore, Modifier.fillMaxWidth(), kind = EchoButtonKind.Secondary)
        EchoButton(stringResource(R.string.sto_not_now), onNotNow, Modifier.fillMaxWidth(), kind = EchoButtonKind.Quiet)
    }
}

/** What the free-up sheet shows: the preview (null while it is read), the choices, and whether it is busy. */
data class FreeUpView(
    val preview: FreeUpDto? = null,
    val loading: Boolean = true,
    val failed: Boolean = false,
    val days: Int = StorageRules.OLD_AUDIO_DEFAULT,
    val oldAudio: Boolean = false,
    val largeImports: Boolean = false,
    val emptyTrash: Boolean = false,
    val applying: Boolean = false
) {
    val chosenBytes: Long
        get() = preview?.items?.let {
            StorageRules.chosenBytes(
                StorageRules.FreeUpSizes(it.oldAudio.bytes, it.largeImports.bytes, it.emptyTrash.bytes),
                oldAudio && it.oldAudio.count > 0,
                largeImports && it.largeImports.count > 0,
                emptyTrash && it.emptyTrash.count > 0
            )
        } ?: 0

    /** Nothing at all to free: the sheet says so instead of three empty choices. */
    val nothing: Boolean get() = preview?.items?.let { it.oldAudio.count + it.largeImports.count + it.emptyTrash.count == 0 } == true

    /** A chosen item whose space only comes back when the Trash is emptied. */
    val later: Boolean
        get() = preview?.items?.let {
            (oldAudio && it.oldAudio.count > 0 && !it.oldAudio.freesNow) ||
                (largeImports && it.largeImports.count > 0 && !it.largeImports.freesNow)
        } == true
}

@Composable
private fun countWords(item: FreeUpItemDto, trash: Boolean): String = when {
    item.count == 0 -> stringResource(R.string.sto_fu_none)
    trash -> pluralStringResource(R.plurals.sto_fu_items, item.count, item.count, StorageRules.size(item.bytes))
    else -> pluralStringResource(R.plurals.sto_fu_recordings, item.count, item.count, StorageRules.size(item.bytes))
}

/**
 * Free up space's body: the three choices with what each frees (old audio with its days, large imports, Empty Trash,
 * which says it can't be undone), where the audio goes, and "Free 1.4 GB" for the chosen ones (off with none). While the
 * first preview is read, a quiet placeholder; with nothing to free, the empty state.
 */
@Composable
fun FreeUpBody(
    view: FreeUpView,
    onDays: (Int) -> Unit,
    onOldAudio: (Boolean) -> Unit,
    onLargeImports: (Boolean) -> Unit,
    onEmptyTrash: (Boolean) -> Unit,
    onFree: () -> Unit,
    onRetry: () -> Unit
) {
    val c = EchoV2.colors
    val margin = EchoTokens.Layout.pagePaddingMobile
    val preview = view.preview
    when {
        preview == null && view.failed -> Column(
            Modifier.fillMaxWidth().padding(horizontal = margin, vertical = EchoTokens.Space.s16),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            Text(stringResource(R.string.sto_fu_error), style = EchoV2.type.body, color = c.textSecondary)
            EchoButton(stringResource(R.string.sto_try_again), onRetry, kind = EchoButtonKind.Secondary)
        }

        preview == null -> Column(
            Modifier.fillMaxWidth().padding(horizontal = margin, vertical = EchoTokens.Space.s16),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
        ) {
            repeat(3) {
                EchoSkeletonBlock(fraction = 0.85f)
                EchoSkeletonBlock(fraction = 0.4f)
            }
        }

        view.nothing -> EchoEmptyState(
            stringResource(R.string.sto_fu_nothing_title),
            stringResource(R.string.sto_fu_nothing_body),
            icon = EchoIcons.Storage
        )

        else -> Column(Modifier.fillMaxWidth()) {
            val items = preview.items
            Column(Modifier.padding(horizontal = EchoTokens.Space.s8)) {
                EchoCheckbox(
                    view.oldAudio && items.oldAudio.count > 0,
                    onOldAudio,
                    stringResource(R.string.sto_fu_old),
                    supporting = countWords(items.oldAudio, trash = false),
                    enabled = items.oldAudio.count > 0
                )
                // The days under the old-audio line; each change reads the preview again.
                val res = LocalContext.current.resources
                Box(Modifier.padding(start = EchoTokens.Space.s48 + EchoTokens.Space.s8, end = EchoTokens.Space.s8)) {
                    EchoSelect(
                        stringResource(R.string.sto_fu_older_than),
                        StorageRules.OLD_AUDIO_DAYS,
                        view.days,
                        onDays,
                        optionLabel = { days -> res.getQuantityString(R.plurals.sto_days, days, days) }
                    )
                }
                EchoCheckbox(
                    view.largeImports && items.largeImports.count > 0,
                    onLargeImports,
                    stringResource(R.string.sto_fu_large),
                    Modifier.padding(top = EchoTokens.Space.s8),
                    supporting = countWords(items.largeImports, trash = false),
                    enabled = items.largeImports.count > 0
                )
                val trash = items.emptyTrash
                EchoCheckbox(
                    view.emptyTrash && trash.count > 0,
                    onEmptyTrash,
                    stringResource(R.string.sto_fu_trash),
                    supporting = if (trash.count > 0 && trash.permanent) {
                        stringResource(R.string.sto_line, countWords(trash, trash = true), stringResource(R.string.sto_fu_permanent))
                    } else {
                        countWords(trash, trash = true)
                    },
                    enabled = trash.count > 0
                )
            }
            Text(
                stringResource(R.string.sto_fu_note) + if (view.later) " " + stringResource(R.string.sto_fu_later) else "",
                style = EchoV2.type.meta,
                color = c.textSecondary,
                modifier = Modifier.padding(horizontal = margin, vertical = EchoTokens.Space.s12)
            )
            val bytes = view.chosenBytes
            EchoButton(
                if (bytes >
                    0
                ) {
                    stringResource(R.string.sto_fu_free, StorageRules.size(bytes))
                } else {
                    stringResource(R.string.sto_fu_free_none)
                },
                onFree,
                Modifier.fillMaxWidth().padding(horizontal = margin),
                enabled = bytes > 0,
                loading = view.applying
            )
        }
    }
}

/**
 * In the player's place while a recording's audio is in the Trash: "Audio is in the Trash. The transcript stays." with
 * Restore audio; once the Trash let go of it, that it was deleted for good, without the button.
 */
@Composable
fun AudioTrashLine(gone: Boolean, restoring: Boolean, onRestore: () -> Unit, modifier: Modifier = Modifier) =
    PlayerPlaceLine(EchoIcons.Delete, stringResource(if (gone) R.string.sto_audio_gone else R.string.sto_audio_trash), modifier) {
        if (!gone) EchoButton(stringResource(R.string.sto_restore), onRestore, kind = EchoButtonKind.Quiet, loading = restoring)
    }

/**
 * In the player's place of a recording somebody sent, where there is nothing to play: only its words were sent (a film
 * somebody imported gives no sound to anybody else), the sender's audio is in the Trash or deleted for good, or it is not
 * there (yet). The same words as Problems.noSound.
 */
@Composable
fun NoSoundLine(sound: SoundKept, modifier: Modifier = Modifier) = when (sound) {
    SoundKept.Stored -> PlayerPlaceLine(EchoIcons.Transcribe, stringResource(R.string.v2_rec_only_words_sent), modifier)
    SoundKept.Trash -> PlayerPlaceLine(EchoIcons.Delete, stringResource(R.string.sto_audio_trash), modifier)
    SoundKept.Gone -> PlayerPlaceLine(EchoIcons.Delete, stringResource(R.string.sto_audio_gone), modifier)
    SoundKept.None, SoundKept.NoFile -> PlayerPlaceLine(EchoIcons.MicOff, stringResource(R.string.v2_rec_audio_not_there), modifier)
}

/** In the same place when only its words came: what went wrong with the rest ([problem], the words of Problems), with Try again. */
@Composable
fun NoAnswerLine(problem: String, modifier: Modifier = Modifier, onAgain: () -> Unit) =
    PlayerPlaceLine(EchoIcons.Error, VmMessages.localize(LocalContext.current.resources, problem), modifier) {
        EchoButton(stringResource(R.string.v2_try_again), onAgain, kind = EchoButtonKind.Quiet)
    }

@Composable
private fun PlayerPlaceLine(icon: ImageVector, words: String, modifier: Modifier, action: @Composable () -> Unit = {}) {
    val c = EchoV2.colors
    Column(modifier.fillMaxWidth().background(c.bgSurface)) {
        EchoDivider()
        Row(
            Modifier
                .fillMaxWidth()
                .padding(
                    start = LocalPageMargin.current,
                    end = EchoTokens.Space.s8,
                    top = EchoTokens.Space.s4,
                    bottom = EchoTokens.Space.s4
                )
                .semantics { liveRegion = LiveRegionMode.Polite },
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            Icon(icon, null, Modifier.size(EchoTokens.Icon.md), tint = c.textSecondary)
            Text(
                words,
                style = EchoV2.type.meta,
                color = c.textSecondary,
                modifier = Modifier.weight(1f).padding(vertical = EchoTokens.Space.s12)
            )
            action()
        }
    }
}

/** The recordings held on this phone for storage: how many, and their size. */
data class HeldSummary(val count: Int, val bytes: Long)

/**
 * Settings › Storage from `GET /api/v1/storage`, top to bottom: the space used (the line with the hours left, the bar or
 * Unlimited, the notice line, what uses space and [recordings]), the plan with Change plan, Extra storage (the running
 * and upcoming add-ons, [addons] or the storage answer's own, with Get more storage), Free up space with the recordings
 * waiting on this phone, and the safety net in a sentence ([StorageSafetyNet], drawn by the page after how long
 * recordings are kept).
 */
@Composable
fun StorageOverview(
    info: StorageInfoDto,
    held: HeldSummary?,
    onFreeUp: (() -> Unit)?,
    onGetMore: (() -> Unit)?,
    onChangePlan: (() -> Unit)? = null,
    addons: com.echoledger.mobile.data.StorageAddonsDto? = null
) {
    StorageSections(info, held, onFreeUp, onGetMore, onChangePlan, addons)
    StorageSafetyNet(info)
}

/** Storage's sections down to Free up space ([StorageOverview] without the safety net's sentence). */
@Composable
fun StorageSections(
    info: StorageInfoDto,
    held: HeldSummary?,
    onFreeUp: (() -> Unit)?,
    onGetMore: (() -> Unit)?,
    onChangePlan: (() -> Unit)?,
    addons: com.echoledger.mobile.data.StorageAddonsDto?,
    recordings: @Composable () -> Unit = {}
) {
    val c = EchoV2.colors
    val margin = LocalPageMargin.current
    val level = StorageRules.Level.of(info.level)
    Column(Modifier.fillMaxWidth().padding(horizontal = margin, vertical = EchoTokens.Space.s8)) {
        val used = usedWords(info)
        val hours = hoursWords(info)
        val line = when {
            info.unlimited -> stringResource(R.string.sto_line, used, stringResource(R.string.sto_unlimited))
            hours != null -> stringResource(R.string.sto_line, used, hours)
            else -> used
        }
        Text(line, style = EchoV2.type.body, color = c.textPrimary)
        val total = info.totalBytes
        if (total != null && total > 0) {
            val share = (info.usedBytes.toFloat() / total).coerceIn(0f, 1f)
            val ink = when (level) {
                StorageRules.Level.FULL, StorageRules.Level.URGENT -> c.danger
                StorageRules.Level.WARNING -> c.warning
                else -> c.accent
            }
            StorageMeter(share, ink, stringResource(R.string.sto_meter), Modifier.padding(top = EchoTokens.Space.s12))
        }
        if (level == StorageRules.Level.NOTICE) {
            val percent = info.percent?.let { StorageRules.percentShown(it) } ?: info.levels?.notice
            if (percent != null) {
                Text(
                    stringResource(R.string.sto_notice, percent),
                    style = EchoV2.type.meta,
                    color = c.textSecondary,
                    modifier = Modifier.padding(top = EchoTokens.Space.s8)
                )
            }
        }
    }
    EchoSectionHeader(stringResource(R.string.sto_whats_using))
    EchoGroupCard {
        EchoSettingRow(stringResource(R.string.sto_audio), value = isolated(StorageRules.size(info.breakdown.audio)))
        EchoSettingRow(stringResource(R.string.sto_screens), value = isolated(StorageRules.size(info.breakdown.screens)))
        EchoSettingRow(stringResource(R.string.sto_files), value = isolated(StorageRules.size(info.breakdown.files)))
        EchoSettingRow(stringResource(R.string.sto_trash), value = isolated(StorageRules.size(info.breakdown.trash)))
    }
    recordings()
    // The plan (and any bonus), with Change plan.
    EchoGroupCard(Modifier.padding(top = EchoTokens.Space.s12)) {
        val planSize = info.plan?.storageBytes?.let { isolated(StorageRules.size(it)) } ?: stringResource(R.string.sto_unlimited)
        val planName = info.plan?.name
        EchoSettingRow(
            stringResource(R.string.sto_plan),
            value = if (planName != null) stringResource(R.string.sto_plan_value, planName, planSize) else planSize
        )
        if (info.bonusBytes > 0) {
            EchoSettingRow(
                stringResource(R.string.sto_bonus),
                value = stringResource(R.string.sto_plus, StorageRules.size(info.bonusBytes))
            )
        }
    }
    onChangePlan?.let { WideButton(stringResource(R.string.sto_change_plan), it, margin) }
    // Extra storage (STO-D): the running add-ons, each with its end, the renewals that start later, and Get more storage.
    val running = addons?.active ?: info.addons
    val upcoming = addons?.upcoming.orEmpty()
    val bought = running.isNotEmpty() || upcoming.isNotEmpty() || info.addonBytes > 0
    if (!info.unlimited && (bought || info.addonsAllowed || addons?.allowed == true)) {
        // The days in the screen's language, as every other date on it ("15 جنوری 2027" in Urdu).
        val locale = com.echoledger.mobile.ui.v2.theme.screenLocale()
        EchoSectionHeader(stringResource(R.string.sto_addon))
        if (bought) {
            EchoGroupCard {
                if (running.isEmpty() && info.addonBytes > 0) {
                    EchoSettingRow(stringResource(R.string.sto_plus, StorageRules.size(info.addonBytes)))
                }
                running.forEach {
                    AddonRow(it, com.echoledger.mobile.core.PlanFormat.dateWithYear(it.endsAt, locale = locale), R.string.sto_addon_until)
                }
                upcoming.forEach {
                    AddonRow(
                        it,
                        com.echoledger.mobile.core.PlanFormat.dateWithYear(it.startsAt, locale = locale),
                        R.string.sto_addon_starts
                    )
                }
            }
        }
        onGetMore?.let { WideButton(getMoreWords(info), it, margin) }
    }
    // Free up space, and the recordings waiting on this phone for it.
    onFreeUp?.let { WideButton(stringResource(R.string.sto_free_up), it, margin, top = EchoTokens.Space.s16) }
    if (held != null && held.count > 0) {
        EchoSectionHeader(stringResource(R.string.sto_waiting_title))
        EchoGroupCard {
            EchoSettingRow(
                pluralStringResource(R.plurals.sto_waiting_count, held.count, held.count, StorageRules.size(held.bytes)),
                subtitle = stringResource(R.string.sto_waiting_line),
                icon = EchoIcons.DevicePhone
            )
        }
    }
}

/** An add-on as the server names it ("+5 GB", kept left to right in Urdu), with the day it ends or starts. */
@Composable
private fun AddonRow(addon: com.echoledger.mobile.data.StorageAddonDto, day: String?, words: Int) {
    EchoSettingRow(
        addon.name?.let(::isolated) ?: stringResource(R.string.sto_plus, StorageRules.size(addon.bytes)),
        subtitle = day?.let { stringResource(words, it) }
    )
}

/** One of the page's actions, as wide as the page. */
@Composable
private fun WideButton(
    label: String,
    onClick: () -> Unit,
    margin: androidx.compose.ui.unit.Dp,
    top: androidx.compose.ui.unit.Dp = EchoTokens.Space.s12
) {
    EchoButton(
        label,
        onClick,
        Modifier.fillMaxWidth().padding(horizontal = margin).padding(top = top),
        kind = EchoButtonKind.Secondary
    )
}

/** The phone's safety net in a sentence, where the storage can fill up (none with Unlimited). */
@Composable
fun StorageSafetyNet(info: StorageInfoDto) {
    val c = EchoV2.colors
    val margin = LocalPageMargin.current
    // The safety net only matters where storage can fill up.
    if (!info.unlimited) {
        Text(
            if (info.fullDeviceDays > 0) {
                pluralStringResource(R.plurals.sto_safety_days, info.fullDeviceDays, info.fullDeviceDays)
            } else {
                stringResource(R.string.sto_safety_wait)
            },
            style = EchoV2.type.meta,
            color = c.textSecondary,
            modifier = Modifier.padding(horizontal = margin, vertical = EchoTokens.Space.s12)
        )
    } else {
        androidx.compose.foundation.layout.Spacer(Modifier.height(EchoTokens.Space.s12))
    }
}

/** The used share of the storage, in the level's ink on the subtle track. */
@Composable
private fun StorageMeter(used: Float, ink: Color, label: String, modifier: Modifier = Modifier) {
    Box(
        modifier
            .fillMaxWidth()
            .height(EchoTokens.Space.s8)
            .clip(RoundedCornerShape(EchoTokens.Radius.full))
            .background(EchoV2.colors.bgSubtle)
            .semantics {
                contentDescription = label
                progressBarRangeInfo = ProgressBarRangeInfo(used, 0f..1f)
            }
    ) {
        Box(Modifier.fillMaxWidth(used).fillMaxHeight().clip(RoundedCornerShape(EchoTokens.Radius.full)).background(ink))
    }
}

/** A size such as "1.8 GB" kept left to right inside Urdu lines, so the unit stays after the number. */
private fun isolated(size: String) = "\u2066$size\u2069"
