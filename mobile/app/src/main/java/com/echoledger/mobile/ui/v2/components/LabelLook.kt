package com.echoledger.mobile.ui.v2.components

import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.compositeOver
import androidx.compose.ui.graphics.lerp
import com.echoledger.mobile.data.ListDto
import com.echoledger.mobile.ui.v2.theme.shadeEnd
import com.echoledger.mobile.ui.v2.workspace.ProjectLook
import java.util.Locale

/**
 * Labels v2 (contract 2.0.0-ce "Icons and colours", plans/LABELS.md, flag labels_v2): the 12 preset colours and grey as
 * their fixed values, in the picker's order; a label's shades from its colour, a preset or a custom one, readable in light
 * and dark (worked out as a project's tile is, so labels and projects look like one family, LB6); the five defaults.
 */
object LabelLook {
    /** The presets by name, in the picker's order (the contract's table); a project's colour of the same name is the same. */
    val PRESETS: Map<String, String> = linkedMapOf(
        "red" to "#e15f56",
        "orange" to "#dc6718",
        "amber" to "#b3820f",
        "yellow" to "#c9a00c",
        "lime" to "#6d9b1e",
        "green" to "#2d9a63",
        "teal" to "#26978f",
        "cyan" to "#1d93b8",
        "blue" to "#458cde",
        "indigo" to "#5f6bd9",
        "purple" to "#9159d6",
        "pink" to "#d7609c",
        "grey" to "#8e8a80"
    )

    /** A new name or a new label is at most this many letters while labels_v2 is on (longer old names are kept). */
    const val MAX_NAME = 30

    /** At most this many labels per person in a workspace while labels_v2 is on. */
    const val MAX_LABELS = 100

    private val HEX = Regex("#[0-9a-fA-F]{6}")

    /** The preset's name for a stored colour (`#rrggbb`, any letter case), or null for a custom one or none. */
    fun presetOf(stored: String?): String? {
        val s = stored?.trim() ?: return null
        return PRESETS.entries.firstOrNull { it.value.equals(s, ignoreCase = true) }?.key
    }

    /** A stored colour as a colour, or null when it is not `#rrggbb`. */
    fun parse(stored: String?): Color? = stored?.trim()?.takeIf { HEX.matches(it) }?.let(::opaque)

    /** `#rrggbb` as an opaque colour. */
    private fun opaque(hex: String): Color {
        val (red, green, blue) = hex.drop(1).chunked(2).map { it.toInt(16) }
        return Color(red, green, blue)
    }

    /**
     * The label's shades on [page] (the page behind it): a soft fill of its colour, its name and icon in a shade of the
     * same colour that reads at 4.5:1 or better on that fill, and its dot at 3:1 or better on the page. Null without a
     * colour (`#rrggbb`).
     */
    fun look(stored: String?, dark: Boolean, page: Color): EchoLabelLook? {
        val base = parse(stored) ?: return null
        val fill = base.copy(alpha = if (dark) 0.26f else 0.16f).compositeOver(page)
        return EchoLabelLook(fill, shade(base, fill, dark, TEXT), shade(base, page, dark, GRAPHIC))
    }

    /** [base] darkened (light theme) or lightened (dark) until it reads at [ratio] on [on]. */
    private fun shade(base: Color, on: Color, dark: Boolean, ratio: Float): Color {
        val toward = shadeEnd(dark)
        var t = 0f
        var c = base
        while (ProjectLook.contrast(c, on) < ratio && t < 1f) {
            t += 0.05f
            c = lerp(base, toward, t)
        }
        return c
    }

    private const val TEXT = 4.5f
    private const val GRAPHIC = 3f

    /** One of the default labels: its key, its English and Urdu names, its preset and its icon. */
    data class Default(val key: String, val english: String, val urdu: String, val colour: String, val icon: String)

    /** The five defaults, in the contract's order. */
    val DEFAULTS: List<Default> = listOf(
        Default("urgent", "Urgent", "فوری", "red", "flame"),
        Default("pending", "Pending", "زیر التوا", "amber", "clock-hour-4"),
        Default("in progress", "In progress", "جاری", "blue", "progress"),
        Default("follow up", "Follow up", "فالو اپ", "purple", "arrow-back-up"),
        Default("done", "Done", "مکمل", "green", "circle-check")
    )

    /**
     * The defaults the person doesn't have: one is there when a list has its English or its Urdu name, capitals and
     * spaces ignored (as the server decides). Add suggested labels shows only while some are missing.
     */
    fun missingDefaults(lists: List<ListDto>): List<Default> {
        val have = lists.map { same(it.name) }.toSet()
        return DEFAULTS.filter { same(it.english) !in have && same(it.urdu) !in have }
    }

    private fun same(name: String): String = name.filterNot(Char::isWhitespace).lowercase(Locale.ROOT)
}
