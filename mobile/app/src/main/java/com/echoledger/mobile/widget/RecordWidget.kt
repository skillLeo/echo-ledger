package com.echoledger.mobile.widget

import android.content.Context
import android.content.Intent
import android.os.Build
import androidx.compose.runtime.Composable
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.DpSize
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.glance.GlanceId
import androidx.glance.GlanceModifier
import androidx.glance.GlanceTheme
import androidx.glance.ImageProvider
import androidx.glance.LocalContext
import androidx.glance.LocalSize
import androidx.glance.action.ActionParameters
import androidx.glance.action.actionParametersOf
import androidx.glance.action.actionStartActivity
import androidx.glance.action.clickable
import androidx.glance.appwidget.GlanceAppWidget
import androidx.glance.appwidget.GlanceAppWidgetReceiver
import androidx.glance.appwidget.SizeMode
import androidx.glance.appwidget.components.CircleIconButton
import androidx.glance.appwidget.cornerRadius
import androidx.glance.appwidget.provideContent
import androidx.glance.appwidget.updateAll
import androidx.glance.background
import androidx.glance.color.ColorProviders
import androidx.glance.color.DynamicThemeColorProviders
import androidx.glance.layout.Alignment
import androidx.glance.layout.Box
import androidx.glance.layout.Column
import androidx.glance.layout.Row
import androidx.glance.layout.Spacer
import androidx.glance.layout.fillMaxHeight
import androidx.glance.layout.fillMaxSize
import androidx.glance.layout.fillMaxWidth
import androidx.glance.layout.height
import androidx.glance.layout.padding
import androidx.glance.layout.size
import androidx.glance.layout.width
import androidx.glance.material3.ColorProviders
import androidx.glance.semantics.contentDescription
import androidx.glance.semantics.semantics
import androidx.glance.text.FontWeight
import androidx.glance.text.Text
import androidx.glance.text.TextAlign
import androidx.glance.text.TextStyle
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.ui.DarkColors
import com.echoledger.mobile.ui.LightColors
import com.echoledger.mobile.ui.toScheme
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock

/**
 * Home-screen widget in three sizes (C4): 2 x 1 (record button and status), 2 x 2 (status, review count, last
 * recording) and 4 x 2 (everything side by side). The Record button starts the recording service through a widget
 * interaction (a guaranteed exemption for starting a microphone foreground service). Colours are the app's tokens,
 * or the wallpaper's when the app uses them.
 */
class RecordWidget : GlanceAppWidget() {
    override val sizeMode: SizeMode = SizeMode.Responsive(setOf(SMALL, SQUARE, WIDE, LARGE))

    override suspend fun provideGlance(context: Context, id: GlanceId) {
        val state = WidgetStateStore.load(context)
        // Settings › Appearance's app language and text size, as the v2 screens use them (kept with the state).
        val words = WidgetWords(com.echoledger.mobile.notify.AppWords.resources(context, state.language), state)
        val scale = com.echoledger.mobile.ui.v2.shell.AppLook.scale(state.textSize)
        provideContent { WidgetLook(words, scale) { GlanceTheme(colors = widgetColors(state.dynamicColour)) { WidgetContent(state) } } }
    }

    companion object {
        val SMALL = DpSize(110.dp, 40.dp)
        val SQUARE = DpSize(110.dp, 110.dp)
        val WIDE = DpSize(250.dp, 110.dp)

        /** 4 x 4 (since v1.6): the last six recordings, each one tap to open. */
        val LARGE = DpSize(250.dp, 250.dp)
    }
}

/** The widget's words in the app language, and its text size on top of the phone's (Settings › Appearance). */
internal val LocalWidgetWords = androidx.compose.runtime.staticCompositionLocalOf<WidgetWords?> { null }
internal val LocalWidgetScale = androidx.compose.runtime.staticCompositionLocalOf { 1f }

/** Draws [content] with the widget's words and its text size ([LocalWidgetWords], [LocalWidgetScale]). */
@Composable
internal fun WidgetLook(words: WidgetWords, scale: Float, content: @Composable () -> Unit) {
    androidx.compose.runtime.CompositionLocalProvider(LocalWidgetWords provides words, LocalWidgetScale provides scale, content = content)
}

/** A widget text size at the person's text size (Settings › Appearance), on top of the phone's own. */
internal fun widgetTextSize(sp: Int, scale: Float): Float = sp * scale

@Composable
private fun sized(sp: Int) = widgetTextSize(sp, LocalWidgetScale.current).sp

/**
 * In Urdu the widget's lines line up at the end, where Urdu starts. The launcher lays the widget out in the phone's
 * direction (Glance gives a widget no direction of its own), so on an English phone this is the right-hand edge.
 */
@Composable
private fun urdu() = LocalWidgetWords.current?.urdu == true

@Composable
private fun aligned(): TextAlign? = if (urdu()) TextAlign.End else null

@Composable
private fun wide(): GlanceModifier = if (urdu()) GlanceModifier.fillMaxWidth() else GlanceModifier

/** EchoLedger's light and dark tokens, or the wallpaper's colours (Android 12+) when the app uses them. */
internal fun widgetColors(dynamic: Boolean): ColorProviders = if (dynamic && Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
    DynamicThemeColorProviders
} else {
    ColorProviders(light = LightColors.toScheme(), dark = DarkColors.toScheme())
}

@Composable
internal fun WidgetContent(state: WidgetState) {
    val size = LocalSize.current
    Box(
        GlanceModifier.fillMaxSize().background(GlanceTheme.colors.surface).cornerRadius(16.dp)
            .padding(horizontal = 12.dp, vertical = if (size.height < 100.dp) 6.dp else 12.dp)
    ) {
        when {
            size.height < 100.dp -> SmallLayout(state)
            size.width >= 230.dp && size.height >= 230.dp -> LargeLayout(state)
            size.width >= 230.dp -> WideLayout(state)
            else -> SquareLayout(state)
        }
    }
}

@Composable
private fun SmallLayout(state: WidgetState) {
    Row(GlanceModifier.fillMaxSize(), verticalAlignment = Alignment.CenterVertically) {
        RecordButton(state, 36.dp)
        Spacer(GlanceModifier.width(10.dp))
        Column(GlanceModifier.defaultWeight().clickable(actionStartActivity<MainActivity>())) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                ReadyDot(state)
                StatusText(state, maxLines = 1)
            }
        }
    }
}

@Composable
private fun SquareLayout(state: WidgetState) {
    Column(GlanceModifier.fillMaxSize()) {
        AppName(state)
        StatusText(state, maxLines = 2)
        ReviewText(state)
        Spacer(GlanceModifier.defaultWeight())
        Row(GlanceModifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
            Spacer(GlanceModifier.defaultWeight())
            RecordButton(state, 44.dp)
        }
    }
}

@Composable
private fun WideLayout(state: WidgetState) {
    Row(GlanceModifier.fillMaxSize(), verticalAlignment = Alignment.CenterVertically) {
        Column(GlanceModifier.defaultWeight().fillMaxHeight()) {
            AppName(state)
            StatusText(state, maxLines = 1)
            ReviewText(state)
            Spacer(GlanceModifier.height(6.dp))
            // Since v1.6: the last two with their progress; before the first refresh, the last one as before.
            if (state.showsContent && state.recent.isNotEmpty()) {
                state.recent.take(2).forEach { RecentRow(it) }
            } else {
                LastRecording(state)
            }
        }
        Spacer(GlanceModifier.width(12.dp))
        RecordButton(state, 52.dp)
    }
}

/** 4 x 4 (since v1.6, Phase 1C I4): the status and Record now on top, then the last six, each one tap to open. */
@Composable
private fun LargeLayout(state: WidgetState) {
    Column(GlanceModifier.fillMaxSize()) {
        Row(GlanceModifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
            Column(GlanceModifier.defaultWeight()) {
                AppName(state)
                StatusText(state, maxLines = 1)
                ReviewText(state)
            }
            Spacer(GlanceModifier.width(12.dp))
            RecordButton(state, 52.dp)
        }
        Spacer(GlanceModifier.height(8.dp))
        if (state.showsContent) {
            state.recent.take(6).forEach { RecentRow(it) }
            if (state.recent.isEmpty()) LastRecording(state)
        }
    }
}

/** One recent recording: its title (or its app, with Hide titles) and its progress or time; a tap opens it. */
@Composable
private fun RecentRow(row: WidgetRow) {
    Column(GlanceModifier.fillMaxWidth().padding(vertical = 3.dp).clickable(openSession(row.id))) {
        Text(
            row.title,
            maxLines = 1,
            style = TextStyle(
                textAlign = aligned(),
                color = GlanceTheme.colors.onSurface,
                fontSize = sized(13),
                fontWeight = FontWeight.Medium
            ),
            modifier = wide()
        )
        Text(
            row.line,
            maxLines = 1,
            style = TextStyle(textAlign = aligned(), color = GlanceTheme.colors.onSurfaceVariant, fontSize = sized(12)),
            modifier = wide()
        )
    }
}

/** The Ready check's dot (since v1.6): green when calls are recorded, red when not, grey when switched off. */
@Composable
private fun ReadyDot(state: WidgetState) {
    val label = LocalWidgetWords.current?.readyLabel ?: state.readyLabel ?: return
    val colour = when (state.ready) {
        "READY" -> androidx.glance.color.ColorProvider(day = READY_DAY, night = READY_NIGHT)
        "NOT_READY" -> GlanceTheme.colors.error
        else -> GlanceTheme.colors.outline
    }
    Box(GlanceModifier.size(8.dp).cornerRadius(4.dp).background(colour).semantics { contentDescription = label }) {}
    Spacer(GlanceModifier.width(6.dp))
}

private val READY_DAY = androidx.compose.ui.graphics.Color(0xFF15803D)
private val READY_NIGHT = androidx.compose.ui.graphics.Color(0xFF4ADE80)

@Composable
private fun AppName(state: WidgetState) {
    Row(
        wide().clickable(actionStartActivity<MainActivity>()),
        horizontalAlignment = if (urdu()) Alignment.End else Alignment.Start,
        verticalAlignment = Alignment.CenterVertically
    ) {
        ReadyDot(state)
        Text(
            "EchoLedger",
            maxLines = 1,
            style = TextStyle(
                textAlign = aligned(),
                color = GlanceTheme.colors.onSurface,
                fontWeight = FontWeight.Medium,
                fontSize = sized(13)
            )
        )
    }
}

@Composable
private fun StatusText(state: WidgetState, maxLines: Int) {
    Text(
        (LocalWidgetWords.current?.statusLine ?: state.statusLine),
        maxLines = maxLines,
        style = TextStyle(
            textAlign = aligned(),
            color = if (state.recording) GlanceTheme.colors.error else GlanceTheme.colors.onSurfaceVariant,
            fontSize = sized(12),
            fontWeight = if (state.recording) FontWeight.Medium else FontWeight.Normal
        ),
        modifier = when {
            state.recording -> wide()
            state.pendingDecisions > 0 -> wide().clickable(openPending())
            state.notReady -> wide().clickable(openReady())
            else -> wide()
        }
    )
}

@Composable
private fun ReviewText(state: WidgetState) {
    (LocalWidgetWords.current?.reviewLine ?: state.reviewLine)?.let {
        Text(
            it,
            maxLines = 1,
            style = TextStyle(
                textAlign = aligned(),
                color = GlanceTheme.colors.primary,
                fontSize = sized(12),
                fontWeight = FontWeight.Medium
            ),
            modifier = wide().clickable(openPending())
        )
    }
}

@Composable
private fun LastRecording(state: WidgetState) {
    if (!state.showsContent) return
    state.lastTitle?.let {
        Text(
            it,
            maxLines = 1,
            style = TextStyle(
                textAlign = aligned(),
                color = GlanceTheme.colors.onSurface,
                fontSize = sized(13),
                fontWeight = FontWeight.Medium
            ),
            modifier = wide()
        )
    }
    state.lastPreview?.let {
        Text(
            it,
            maxLines = 2,
            style = TextStyle(textAlign = aligned(), color = GlanceTheme.colors.onSurfaceVariant, fontSize = sized(12)),
            modifier = wide()
        )
    }
}

/** Record / Stop as a round button (nothing before pairing: the status line says to open the app). */
@Composable
private fun RecordButton(state: WidgetState, size: Dp) {
    if (!state.paired) return
    val context = LocalContext.current
    // Through the tile's trampoline (v2.1 UX-24): it records only when the app could (signed in, set up, microphone
    // allowed), else opens the app where it asks or says why; it stops a recording under way.
    val toggle = Intent(context, com.echoledger.mobile.tile.TileTrampolineActivity::class.java)
        .putExtra(com.echoledger.mobile.tile.TileTrampolineActivity.EXTRA_FROM, "home-screen widget")
    CircleIconButton(
        imageProvider = ImageProvider(if (state.recording) R.drawable.ic_widget_stop else R.drawable.ic_stat_rec),
        contentDescription = LocalWidgetWords.current?.buttonLabel ?: state.buttonLabel,
        onClick = androidx.glance.appwidget.action.actionStartActivity(toggle),
        modifier = GlanceModifier.size(size),
        backgroundColor = if (state.recording) GlanceTheme.colors.error else GlanceTheme.colors.primary,
        contentColor = if (state.recording) GlanceTheme.colors.onError else GlanceTheme.colors.onPrimary
    )
}

/** Opens one recording (since v1.6). */
private fun openSession(id: String) = actionStartActivity<MainActivity>(
    actionParametersOf(ActionParameters.Key<String>(MainActivity.EXTRA_OPEN) to MainActivity.OPEN_SESSION_PREFIX + id)
)

/** Opens the Ready check, where each problem has its fix (since v1.6). */
private fun openReady() = actionStartActivity<MainActivity>(
    actionParametersOf(ActionParameters.Key<String>(MainActivity.EXTRA_OPEN) to MainActivity.OPEN_READY)
)

/** Opens the Record tab's list of recordings waiting for Keep / Discard (glance passes parameters as intent extras). */
private fun openPending() = actionStartActivity<MainActivity>(
    actionParametersOf(ActionParameters.Key<String>(MainActivity.EXTRA_OPEN) to MainActivity.OPEN_PENDING)
)

class RecordWidgetReceiver : GlanceAppWidgetReceiver() {
    override val glanceAppWidget: GlanceAppWidget = RecordWidget()
}

/** Widget state cache (small JSON in private prefs) + refresh helper. */
object WidgetStateStore {
    private const val PREFS = "echoledger_widget"
    private const val KEY = "state"

    /** One refresh reads and keeps at a time: an older one still at work never writes over what a newer one kept. */
    private val turn = Mutex()

    fun load(context: Context): WidgetState = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getString(KEY, null)
        ?.let { runCatching { ApiJson.decodeFromString(WidgetState.serializer(), it) }.getOrNull() } ?: WidgetState()

    fun save(context: Context, state: WidgetState) {
        context.getSharedPreferences(
            PREFS,
            Context.MODE_PRIVATE
        ).edit().putString(KEY, ApiJson.encodeToString(WidgetState.serializer(), state)).apply()
    }

    suspend fun refresh(context: Context) {
        turn.withLock { keepNow(context) }
        runCatching { RecordWidget().updateAll(context) }
    }

    private suspend fun keepNow(context: Context) {
        val graph = (context.applicationContext as EchoLedgerApp).graph
        val settings = graph.settings.current()
        // With App lock on, no titles or transcript text are stored for (or shown on) the home screen; with Hide titles
        // (since v1.6) a recording is named by its app only and no transcript text is kept.
        val shown = if (settings.appLockEnabled) emptyList() else graph.library.items.value.filter { !it.deleted }
        val latest = shown.firstOrNull()
        val words = com.echoledger.mobile.notify.AppWords.resources(context, com.echoledger.mobile.ui.v2.shell.AppLook.choice(settings))
        save(
            context,
            WidgetState(
                recording = RecordingService.isRecording,
                armed = settings.autoRecordArmed,
                paired = settings.paired,
                lastTitle = latest?.let { if (settings.widgetHideTitles) null else it.title },
                lastPreview = latest?.takeUnless { settings.widgetHideTitles }?.transcript?.preview,
                pendingDecisions = graph.recordings.pendingDecisions().size,
                locked = settings.appLockEnabled,
                dynamicColour = settings.dynamicColour,
                recent = recentRows(shown, settings.widgetHideTitles, java.time.LocalDate.now(), words),
                ready = com.echoledger.mobile.recording.ReadinessWatch.lastChip(context),
                language = com.echoledger.mobile.ui.v2.shell.AppLook.choice(settings),
                textSize = settings.textSize
            )
        )
    }

    /** The latest six, newest first: the title (or the app with [hideTitles]), and the progress, a problem or the time. */
    fun recentRows(
        items: List<com.echoledger.mobile.data.LibraryItem>,
        hideTitles: Boolean,
        today: java.time.LocalDate,
        /** The app language's words (the v2 Library's); null: classic's English rows. */
        res: android.content.res.Resources? = null
    ): List<WidgetRow> = if (res != null) {
        localRows(items, hideTitles, res)
    } else {
        items.sortedByDescending { it.startedAt.orEmpty() }.take(6).map { item ->
            val app = com.echoledger.mobile.core.SourceApp.from(item.sourceApp)
            val generic = com.echoledger.mobile.ui.design.untitled(app)
            val title = if (hideTitles) generic else item.title?.takeIf { it.isNotBlank() } ?: generic
            val line = when (com.echoledger.mobile.core.ItemStatus.of(item)) {
                com.echoledger.mobile.core.ItemStatus.FAILED -> "Transcription failed"

                com.echoledger.mobile.core.ItemStatus.NO_AUDIO -> "No audio"

                else -> com.echoledger.mobile.core.RowProgress.of(item)?.text
                    ?: com.echoledger.mobile.ui.design.rowTime(item.startedAt, today)
            }
            WidgetRow(item.id, title, line)
        }
    }

    /** The latest six in the app language: as the v2 Library says a row's app, progress, problem and time. */
    private fun localRows(
        items: List<com.echoledger.mobile.data.LibraryItem>,
        hideTitles: Boolean,
        res: android.content.res.Resources
    ): List<WidgetRow> {
        val text = com.echoledger.mobile.ui.v2.shell.V2Text.from(res)
        val locale = res.configuration.locales[0] ?: java.util.Locale.getDefault()
        val now = java.time.ZonedDateTime.now()
        return items.sortedByDescending { it.startedAt.orEmpty() }.take(6).map { item ->
            val generic = text.sourceName(item.sourceApp)
            val title = if (hideTitles) generic else item.title?.takeIf { it.isNotBlank() } ?: generic
            val stage = com.echoledger.mobile.core.RowProgress.of(item)
            val line = when (com.echoledger.mobile.core.ItemStatus.of(item)) {
                com.echoledger.mobile.core.ItemStatus.FAILED -> res.getString(R.string.w2_failed)

                com.echoledger.mobile.core.ItemStatus.NO_AUDIO -> res.getString(R.string.v2_lib_row_no_audio)

                else -> when (stage?.step) {
                    com.echoledger.mobile.core.RowProgress.Step.UPLOADING ->
                        stage.percent?.let { res.getString(R.string.w2_uploading_pct, it) } ?: res.getString(R.string.v2_uploading)

                    com.echoledger.mobile.core.RowProgress.Step.TRANSCRIBING -> listOfNotNull(
                        res.getString(R.string.v2_transcribing),
                        com.echoledger.mobile.ui.v2.library.transcribingDetails(res, item.transcript?.finalProgress)
                    ).joinToString(" · ")

                    null -> com.echoledger.mobile.ui.v2.library.LibraryModel.time(item, now, text, locale)

                    else -> com.echoledger.mobile.ui.v2.library.conversionWords(res, item).orEmpty()
                }
            }
            WidgetRow(item.id, title, line)
        }
    }
}
