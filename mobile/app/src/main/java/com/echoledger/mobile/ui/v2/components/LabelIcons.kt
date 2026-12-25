package com.echoledger.mobile.ui.v2.components

import android.content.Context
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Info
import androidx.compose.runtime.Composable
import androidx.compose.runtime.ReadOnlyComposable
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.graphics.vector.addPathNodes
import androidx.compose.ui.platform.LocalContext
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import java.util.Locale
import java.util.concurrent.ConcurrentHashMap
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json

/**
 * The shared label and project icons (contract 2.0.0-ce "Icons and colours"), as every app has them: assets/label_icons.json
 * is the phone's copy of tokens/icons/labels.json, which `npm run build` in tokens/ writes. Each icon has its Tabler name,
 * the English and Urdu words the picker finds it by, and its drawing on the 24-unit grid, drawn here with the phone's icon
 * stroke, round ends and one ink that Icon() tints. The file is read once; each drawing is made the first time it is shown.
 * A name the list doesn't have draws the label's dot, as the contract says an app that doesn't know an icon does.
 */
object LabelIcons {
    /** One icon of the list: its name, its words, and its drawing (SVG path data). */
    @Serializable
    data class Entry(
        val name: String,
        val en: List<String>,
        val ur: List<String>,
        /** It points along the reading direction (an arrow, a chat bubble), so it mirrors in right to left. */
        val directional: Boolean = false,
        /** The outline, drawn with the stroke. */
        val paths: List<String>,
        /** Dots, drawn filled. */
        val fills: List<String> = emptyList()
    )

    /** One of the picker's groups (Status, Work, People…), by its name in the list (English). */
    @Serializable
    data class Group(val name: String, val icons: List<Entry>)

    @Serializable
    private data class IconFile(val groups: List<Group>)

    /** The list, its groups in the pickers' order, and the drawings made so far. */
    class Catalogue internal constructor(val groups: List<Group>) {
        /** Every icon, in the list's order. */
        val icons: List<Entry> = groups.flatMap { it.icons }

        private val byName: Map<String, Entry> = icons.associateBy { it.name }
        private val drawn = ConcurrentHashMap<String, ImageVector>()

        /** The icon of that name, or null when the list doesn't have it. */
        fun entry(name: String?): Entry? = name?.let(byName::get)

        /** The drawing for a label's icon name, or null for its dot (no icon, or one the list doesn't have). */
        fun vector(name: String?): ImageVector? {
            val icon = entry(name) ?: return null
            return drawn.getOrPut(icon.name) { draw(icon) }
        }
    }

    /** The phone's copy in the app's assets. */
    const val ASSET = "label_icons.json"

    private val json = Json { ignoreUnknownKeys = true }

    @Volatile
    private var loaded: Catalogue? = null

    /** The list, read from the app's assets the first time it is asked for (an unreadable file leaves every label its dot). */
    fun of(context: Context): Catalogue = loaded ?: synchronized(this) {
        loaded ?: runCatching { parse(context.applicationContext.assets.open(ASSET).bufferedReader().use { it.readText() }) }
            .getOrElse { Catalogue(emptyList()) }
            .also { loaded = it }
    }

    /** The list from the file's text. */
    fun parse(text: String): Catalogue = Catalogue(json.decodeFromString(IconFile.serializer(), text).groups)

    /** The list on this screen. */
    val current: Catalogue
        @Composable
        @ReadOnlyComposable
        get() = of(LocalContext.current)

    /**
     * Whether [icon] is what a search asks for: its name, or one of its English or Urdu words, holds every word typed,
     * capitals and hyphens aside (as the computer's picker finds them).
     */
    fun matches(icon: Entry, query: String): Boolean {
        val asked = fold(query).split(SPACES).filter { it.isNotEmpty() }
        if (asked.isEmpty()) return true
        val said = (listOf(icon.name) + icon.en + icon.ur).joinToString(" | ") { fold(it) }
        return asked.all { it in said }
    }

    /** The icon's name for screen readers: its first word in the screen's language. */
    fun words(icon: Entry, urdu: Boolean): String = (if (urdu) icon.ur.firstOrNull() else null) ?: icon.en.firstOrNull() ?: icon.name

    private fun fold(text: String): String = text.lowercase(Locale.ROOT).replace('-', ' ').trim()

    private val SPACES = Regex("\\s+")

    /** The ink the drawings are made in: a Material icon's, so they tint like the rest. */
    private val INK: Brush = checkNotNull(firstInk(Icons.Outlined.Info.root))

    /** Tabler's grid, the drawings' units. */
    private const val GRID = 24f

    /** The phone's icon stroke on that grid, as its other line icons have it (EchoIcons' Lucide ones; no token holds one). */
    private const val STROKE = 2f

    private fun draw(icon: Entry): ImageVector {
        val builder = ImageVector.Builder(
            name = "LabelIcon.${icon.name}",
            defaultWidth = EchoTokens.Icon.lg,
            defaultHeight = EchoTokens.Icon.lg,
            viewportWidth = GRID,
            viewportHeight = GRID,
            autoMirror = icon.directional
        )
        icon.paths.forEach { d ->
            builder.addPath(
                addPathNodes(d),
                stroke = INK,
                strokeLineWidth = STROKE,
                strokeLineCap = StrokeCap.Round,
                strokeLineJoin = StrokeJoin.Round
            )
        }
        icon.fills.forEach { d -> builder.addPath(addPathNodes(d), fill = INK) }
        return builder.build()
    }
}
