package com.echoledger.mobile.shortcuts

import android.content.Context
import android.content.Intent
import android.content.res.Resources
import androidx.core.content.pm.ShortcutInfoCompat
import androidx.core.content.pm.ShortcutManagerCompat
import androidx.core.graphics.drawable.IconCompat
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.R
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.tile.TileTrampolineActivity

/**
 * v2.1 UX-24: what a long press on the EchoLedger icon offers, at most four (Google's advice), in this order: Record
 * (starts Record now; never stops one, it opens the recording under way), Voice note, Assist (Live Assist's start, only
 * while Live Assist is on for the person) and Search (the Library's search). Dynamic shortcuts, published again at each
 * start of the app and when its language changes, so their words are the app's own (English or Urdu, as chosen in the
 * app, not the phone's); only once the person is signed in and set up, and all taken away at sign-out. A pinned Assist
 * shortcut is turned off while Live Assist is off. The icons are the app's own for the same actions.
 *
 * The same action done inside the app is reported ([reportUsed]), so the launcher ranks what the person really uses.
 */
object AppShortcuts {
    const val RECORD = "record"
    const val VOICE_NOTE = "voice_note"
    const val ASSIST = "live_assist"
    const val SEARCH = "search"

    /** The order they show in (rank 0 first). */
    val IDS = listOf(RECORD, VOICE_NOTE, ASSIST, SEARCH)

    /** What MainActivity opens for a shortcut ([MainActivity.EXTRA_OPEN]); Record goes through the tile's trampoline. */
    const val OPEN_VOICE_NOTE = "voice_note"
    const val OPEN_ASSIST = "assist"
    const val OPEN_SEARCH = "search"
    val OPENS = setOf(OPEN_VOICE_NOTE, OPEN_ASSIST, OPEN_SEARCH)

    /** The capture log's word for a recording started from the shortcut. */
    const val FROM = "App shortcut"

    /** One shortcut's words, icon and where it goes. */
    data class Spec(val id: String, val short: Int, val long: Int, val icon: Int, val open: String?)

    val specs = listOf(
        Spec(RECORD, R.string.shortcut_record, R.string.shortcut_record_long, R.drawable.ic_shortcut_record, null),
        Spec(
            VOICE_NOTE,
            R.string.shortcut_voice_note,
            R.string.shortcut_voice_note_long,
            R.drawable.ic_shortcut_voice_note,
            OPEN_VOICE_NOTE
        ),
        Spec(ASSIST, R.string.shortcut_assist, R.string.shortcut_assist_long, R.drawable.ic_shortcut_assist, OPEN_ASSIST),
        Spec(SEARCH, R.string.shortcut_search, R.string.shortcut_search_long, R.drawable.ic_shortcut_search, OPEN_SEARCH)
    )

    /** The intent a shortcut starts. */
    fun intentFor(context: Context, spec: Spec): Intent = if (spec.open == null) {
        Intent(context, TileTrampolineActivity::class.java)
            .setAction(Intent.ACTION_VIEW)
            .putExtra(TileTrampolineActivity.EXTRA_FROM, FROM)
            .putExtra(TileTrampolineActivity.EXTRA_START_ONLY, true)
    } else {
        Intent(context, MainActivity::class.java)
            .setAction(Intent.ACTION_VIEW)
            .putExtra(MainActivity.EXTRA_OPEN, spec.open)
    }

    /** The shortcuts in the words of [res] (the app's language); Assist only when Live Assist is on ([assist]). */
    fun build(context: Context, res: Resources, assist: Boolean): List<ShortcutInfoCompat> =
        specs.filter { assist || it.id != ASSIST }.mapIndexed { rank, spec ->
            ShortcutInfoCompat.Builder(context, spec.id)
                .setShortLabel(res.getString(spec.short))
                .setLongLabel(res.getString(spec.long))
                .setIcon(IconCompat.createWithResource(context, spec.icon))
                .setIntent(intentFor(context, spec))
                .setRank(rank)
                .build()
        }

    /**
     * Publishes them in the app language [choice] (`en`, `ur`, `system`) when the person is [ready] (signed in and set
     * up): each start, and when any of these changes. Not ready: none, at all. A pinned Assist follows [assist]. Best effort.
     */
    fun publish(context: Context, choice: String, assist: Boolean, ready: Boolean) {
        runCatching {
            if (!ready) {
                ShortcutManagerCompat.removeAllDynamicShortcuts(context)
                return@runCatching
            }
            val res = AppWords.resources(context, choice)
            // A disabled shortcut can't be published: a pinned Assist is turned on again first.
            if (assist) ShortcutManagerCompat.enableShortcuts(context, build(context, res, true).filter { it.id == ASSIST })
            ShortcutManagerCompat.setDynamicShortcuts(context, build(context, res, assist))
            if (!assist) ShortcutManagerCompat.disableShortcuts(context, listOf(ASSIST), res.getString(R.string.shortcut_assist_off))
        }
    }

    /** The person did [id]'s action inside the app (a launch from the shortcut itself is counted by Android). */
    fun reportUsed(context: Context, id: String) = reporter(context.applicationContext, id)

    /** Tells the launcher; tests listen here instead. Best effort. */
    @androidx.annotation.VisibleForTesting
    var reporter: (Context, String) -> Unit = { context, id -> runCatching { ShortcutManagerCompat.reportShortcutUsed(context, id) } }
}
