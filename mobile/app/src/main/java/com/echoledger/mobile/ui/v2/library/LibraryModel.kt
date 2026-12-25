package com.echoledger.mobile.ui.v2.library

import androidx.compose.ui.graphics.vector.ImageVector
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.formatClock
import com.echoledger.mobile.ui.v2.shell.V2Text
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.ZonedDateTime
import java.time.format.DateTimeFormatter
import java.time.temporal.ChronoUnit
import java.util.Locale

/** Where a recording stands, as one word on its row. [Done] shows nothing. */
enum class RowStatus { Done, Untranscribed, Transcribing, Failed }

/** The saved views of Library (docs/v2/IA.md 2.1): quick filters that combine. */
enum class SavedView { Today, Untranscribed }

/** One Library row, worked out from a [LibraryItem]: everything the row shows, nothing it has to compute. */
data class V2Row(
    val id: String,
    val title: String,
    val meta: String,
    val time: String,
    val duration: String,
    val icon: ImageVector,
    val source: String,
    val status: RowStatus,
    val item: LibraryItem
)

/** Turns the library into rows and applies the saved views and the search; no Android or Compose state. */
object LibraryModel {
    /** Kept as audio, waiting for Transcribe (2.0.0-j `status: audio_only`). */
    fun audioOnly(item: LibraryItem): Boolean = item.status == "audio_only"

    fun status(item: LibraryItem): RowStatus {
        val t = item.transcript
        return when {
            t?.finalStatus == "failed" || item.status == "failed" -> RowStatus.Failed
            t == null || t.finalStatus == null || t.finalStatus == "none" -> RowStatus.Untranscribed
            t.finalStatus == "completed" -> RowStatus.Done
            else -> RowStatus.Transcribing
        }
    }

    fun icon(app: SourceApp): ImageVector = when (app) {
        SourceApp.WHATSAPP, SourceApp.WHATSAPP_WEB, SourceApp.TELEGRAM, SourceApp.SIGNAL, SourceApp.MESSENGER,
        SourceApp.INSTAGRAM, SourceApp.SLACK, SourceApp.DISCORD -> EchoIcons.WhatsApp

        SourceApp.WHATSAPP_BUSINESS -> EchoIcons.WhatsAppBusiness

        SourceApp.GOOGLE_MEET, SourceApp.ZOOM, SourceApp.MICROSOFT_TEAMS, SourceApp.SKYPE -> EchoIcons.Meeting

        SourceApp.PHONE_CALL -> EchoIcons.PhoneCall

        SourceApp.VOICE_NOTE -> EchoIcons.VoiceNote

        SourceApp.OTHER -> EchoIcons.Library
    }

    private fun started(item: LibraryItem, zone: ZoneId): ZonedDateTime? =
        runCatching { OffsetDateTime.parse(item.startedAt).atZoneSameInstant(zone) }.getOrNull()

    /**
     * The time on the row, WhatsApp style: 10:42 today, "Yesterday", the weekday within the week, then the date as
     * classic writes it (`rowTime`, "Oct 20").
     * Digits are always Latin; names follow [locale].
     */
    fun time(item: LibraryItem, now: ZonedDateTime, text: V2Text, locale: Locale): String {
        val at = started(item, now.zone) ?: return ""
        val days = ChronoUnit.DAYS.between(at.toLocalDate(), now.toLocalDate())
        return when {
            days <= 0L -> at.format(DateTimeFormatter.ofPattern("HH:mm", Locale.ROOT))

            days == 1L -> text.yesterday

            days < 7L -> at.format(DateTimeFormatter.ofPattern("EEE", locale))

            // Classic's row date ("Oct 20"), the same as desktop's; another year adds the year.
            else -> com.echoledger.mobile.ui.design.rowTime(item.startedAt, now.toLocalDate(), now.zone, locale)
                .let { if (at.year == now.year) it else "$it ${at.year}" }
        }.let { latinDigits(it) }
    }

    fun isToday(item: LibraryItem, now: ZonedDateTime): Boolean = started(item, now.zone)?.toLocalDate() == now.toLocalDate()

    /** One meta line: the project, then what was said ("Acme · New rate for…"); else where it came from. */
    fun meta(item: LibraryItem, source: String): String {
        val said = item.transcript?.preview?.lineSequence()?.firstOrNull { it.isNotBlank() }?.trim()
        val project = item.client?.name?.takeIf { it.isNotBlank() }
        return listOfNotNull(project, said).joinToString(" · ").ifEmpty { source }
    }

    fun row(item: LibraryItem, now: ZonedDateTime, text: V2Text, locale: Locale): V2Row {
        val app = SourceApp.from(item.sourceApp)
        val source = text.sourceName(item.sourceApp)
        return V2Row(
            id = item.id,
            title = item.title?.takeIf { it.isNotBlank() } ?: source,
            // STO-A: retention moved its audio to Trash (the transcript stays), said first.
            meta = meta(item, source).let { m -> if (item.audioDeletedAt != null) "${text.audioInTrash} · $m" else m },
            time = time(item, now, text, locale),
            duration = item.durationMs?.takeIf { it > 0 }?.let { formatClock(it + 500) }.orEmpty(),
            icon = icon(app),
            source = source,
            status = status(item),
            item = item
        )
    }

    /** The rows the saved [views] and the [query] leave, newest first; deleted items never show. */
    fun rows(
        items: List<LibraryItem>,
        views: Set<SavedView>,
        query: String,
        now: ZonedDateTime,
        text: V2Text,
        locale: Locale
    ): List<V2Row> {
        val q = query.trim()
        return items.asSequence()
            .filter { !it.deleted }
            .filter { SavedView.Today !in views || isToday(it, now) }
            .filter { SavedView.Untranscribed !in views || status(it) == RowStatus.Untranscribed || status(it) == RowStatus.Failed }
            .map { row(it, now, text, locale) }
            .filter {
                q.isEmpty() || it.title.contains(q, true) || it.meta.contains(q, true) ||
                    it.item.client?.name?.contains(q, true) == true
            }
            .sortedByDescending { it.item.startedAt ?: it.item.updatedAt }
            .toList()
    }

    /** labels_v2: each list's icon by its name in lower case (labels on recordings are spelt as on each one). */
    fun labelIcons(lists: List<com.echoledger.mobile.data.ListDto>): Map<String, String> =
        lists.mapNotNull { l -> l.icon?.let { l.name.trim().lowercase(java.util.Locale.ROOT) to it } }.toMap()

    /**
     * labels_v2: the icons of [item]'s labels that [draw] has a drawing for (the shared list's), by the label as spelt on
     * it (the others keep their dot).
     */
    fun rowIcons(
        item: LibraryItem,
        icons: Map<String, String>,
        draw: (String) -> androidx.compose.ui.graphics.vector.ImageVector?
    ): Map<String, androidx.compose.ui.graphics.vector.ImageVector> =
        item.labels.mapNotNull { l ->
            val name = icons[l.trim().lowercase(java.util.Locale.ROOT)]
            name?.let(draw)?.let { l to it }
        }.toMap()

    /** A label's stored colour on [item] (its `label_colors`, the label matched ignoring capitals); null without one. */
    fun labelColour(item: LibraryItem, label: String): String? =
        item.labelColors[label] ?: item.labelColors.entries.firstOrNull { it.key.equals(label, ignoreCase = true) }?.value

    /**
     * Days until retention moves it to Trash (docs/API.md 2.0.0-i): the hours left divided by 24, rounded up, never
     * below 0, from [expiresAt] and the phone's clock; null when it has none (kept forever, still recording).
     */
    fun daysLeft(expiresAt: String?, now: java.time.Instant = com.echoledger.mobile.util.AppClock.now()): Int? {
        val at = expiresAt?.let { runCatching { OffsetDateTime.parse(it).toInstant() }.getOrNull() } ?: return null
        val hours = java.time.Duration.between(now, at).toMinutes() / 60.0
        return kotlin.math.ceil(hours / 24.0).toInt().coerceAtLeast(0)
    }

    /** How long a view may be `making` with the recording unchanged before the server calls it failed (2.0.0-n). */
    val VIEWS_STALE: java.time.Duration = java.time.Duration.ofMinutes(20)

    /**
     * When the Library reads a stale row's views again: as it opens, then about 5 and 15 minutes on (each wait after
     * the one before).
     */
    val VIEWS_RECHECKS: List<Long> = listOf(0L, 5 * 60_000L, 10 * 60_000L)

    /** A row whose view is still `making` [VIEWS_STALE] after the recording last changed (its transcript finishing). */
    fun viewsStale(item: LibraryItem, now: java.time.Instant = com.echoledger.mobile.util.AppClock.now()): Boolean {
        if (item.transcript?.views?.status != "making") return false
        val changed = runCatching { OffsetDateTime.parse(item.updatedAt).toInstant() }.getOrNull() ?: return false
        return java.time.Duration.between(changed, now) > VIEWS_STALE
    }

    /** Arabic-Indic and Eastern Arabic digits to Latin ones: times and durations stay 0-9 in every language. */
    fun latinDigits(s: String): String = buildString(s.length) {
        for (ch in s) {
            append(
                when (ch) {
                    in '٠'..'٩' -> '0' + (ch - '٠')
                    in '۰'..'۹' -> '0' + (ch - '۰')
                    else -> ch
                }
            )
        }
    }
}
