package com.echoledger.mobile.ui.v2.workspace

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.wrapContentSize
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.MenuBook
import androidx.compose.material.icons.outlined.Balance
import androidx.compose.material.icons.outlined.BarChart
import androidx.compose.material.icons.outlined.Build
import androidx.compose.material.icons.outlined.Business
import androidx.compose.material.icons.outlined.Code
import androidx.compose.material.icons.outlined.Description
import androidx.compose.material.icons.outlined.Eco
import androidx.compose.material.icons.outlined.FavoriteBorder
import androidx.compose.material.icons.outlined.Flag
import androidx.compose.material.icons.outlined.Flight
import androidx.compose.material.icons.outlined.Group
import androidx.compose.material.icons.outlined.Home
import androidx.compose.material.icons.outlined.LocalShipping
import androidx.compose.material.icons.outlined.MedicalServices
import androidx.compose.material.icons.outlined.Mic
import androidx.compose.material.icons.outlined.MonetizationOn
import androidx.compose.material.icons.outlined.MusicNote
import androidx.compose.material.icons.outlined.Palette
import androidx.compose.material.icons.outlined.Person
import androidx.compose.material.icons.outlined.Phone
import androidx.compose.material.icons.outlined.PhotoCamera
import androidx.compose.material.icons.outlined.Public
import androidx.compose.material.icons.outlined.RocketLaunch
import androidx.compose.material.icons.outlined.School
import androidx.compose.material.icons.outlined.ShoppingCart
import androidx.compose.material.icons.outlined.Smartphone
import androidx.compose.material.icons.outlined.StarOutline
import androidx.compose.material.icons.outlined.Storefront
import androidx.compose.material.icons.outlined.Work
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.compositeOver
import androidx.compose.ui.graphics.lerp
import androidx.compose.ui.graphics.luminance
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.isSpecified
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.shadeEnd
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import java.text.BreakIterator
import java.util.Locale
import java.util.zip.CRC32

/** How a project's tile draws in one theme: its fill, and the initials or icon on it (at least AA, 4.5:1). */
data class ProjectTileColours(val fill: Color, val content: Color)

/**
 * A project's look (contract 2.0.0-cd, flag projects_v2): one of 30 icons or its initials, on one of 8 colours, the
 * colour by name the same as the labels' preset of that name. Without a chosen colour a project has the one its name
 * picks (CRC-32 of the trimmed lower-case name, modulo 8), so the phone shows the server's default while the name is
 * typed; an icon the phone does not know draws the initials.
 */
object ProjectLook {
    /** The colours in the contract's order (the default's index is CRC-32 modulo 8 into this list). */
    val COLOURS: List<String> = listOf("teal", "blue", "indigo", "purple", "pink", "red", "amber", "green")

    /**
     * The presets' values ("Icons and colours", 2.0.0-ce), which the light theme's label dots are as they are: the base
     * each theme draws its shades from.
     */
    private val BASE: Map<String, Color> = mapOf(
        "teal" to EchoTokens.Light.labelTealDot,
        "blue" to EchoTokens.Light.labelBlueDot,
        "indigo" to EchoTokens.Light.labelIndigoDot,
        "purple" to EchoTokens.Light.labelPurpleDot,
        "pink" to EchoTokens.Light.labelPinkDot,
        "red" to EchoTokens.Light.labelRedDot,
        "amber" to EchoTokens.Light.labelAmberDot,
        "green" to EchoTokens.Light.labelGreenDot
    )

    /** The 30 icons by their contract (Tabler) name, in the picker's order, as the closest Material icon. */
    val ICONS: Map<String, ImageVector> = linkedMapOf(
        "briefcase" to Icons.Outlined.Work,
        "building" to Icons.Outlined.Business,
        "building-store" to Icons.Outlined.Storefront,
        "user" to Icons.Outlined.Person,
        "users" to Icons.Outlined.Group,
        "phone" to Icons.Outlined.Phone,
        "device-mobile" to Icons.Outlined.Smartphone,
        "code" to Icons.Outlined.Code,
        "heart" to Icons.Outlined.FavoriteBorder,
        "home" to Icons.Outlined.Home,
        "star" to Icons.Outlined.StarOutline,
        "rocket" to Icons.Outlined.RocketLaunch,
        "school" to Icons.Outlined.School,
        "stethoscope" to Icons.Outlined.MedicalServices,
        "scale" to Icons.Outlined.Balance,
        "shopping-cart" to Icons.Outlined.ShoppingCart,
        "truck" to Icons.Outlined.LocalShipping,
        "plane" to Icons.Outlined.Flight,
        "camera" to Icons.Outlined.PhotoCamera,
        "microphone" to Icons.Outlined.Mic,
        "music" to Icons.Outlined.MusicNote,
        "palette" to Icons.Outlined.Palette,
        "book" to Icons.AutoMirrored.Outlined.MenuBook,
        "file-text" to Icons.Outlined.Description,
        "chart-bar" to Icons.Outlined.BarChart,
        "coin" to Icons.Outlined.MonetizationOn,
        "tool" to Icons.Outlined.Build,
        "leaf" to Icons.Outlined.Eco,
        "world" to Icons.Outlined.Public,
        "flag" to Icons.Outlined.Flag
    )

    /** A description's limit (counted after the server's cleaning; the field stops there). */
    const val DESCRIPTION_MAX = 140

    /** The colour a project with none chosen has: CRC-32 (IEEE) of its trimmed, lower-case UTF-8 name, modulo 8. */
    fun defaultColour(name: String): String {
        val crc = CRC32()
        crc.update(name.trim().lowercase(Locale.ROOT).toByteArray(Charsets.UTF_8))
        return COLOURS[(crc.value % COLOURS.size).toInt()]
    }

    /** The project's colour: the server's when it is one of the eight, else its name's default (an older server). */
    fun colourOf(project: ClientDto): String = project.colorToken?.takeIf { it in BASE } ?: defaultColour(project.name)

    /** The project's icon, or null for its initials (none chosen, or a name this phone does not know). */
    fun iconOf(project: ClientDto): ImageVector? = project.icon?.let { ICONS[it] }

    /**
     * The initials while there is no icon: its `avatar` when set, else the first letter of each of its first two words
     * (one word: its first two letters), in upper case. A letter is a whole character as the reader sees it, so an
     * accented or Urdu letter keeps its marks.
     */
    fun initials(name: String, avatar: String? = null): String {
        avatar?.trim()?.takeIf { it.isNotEmpty() }?.let { return it }
        val written = name.trim().split(Regex("\\s+")).filter { it.isNotEmpty() }
        // "Ali & Sons" is AS: a sign is no letter. A name of signs alone keeps them.
        val words = written.map { it.replace(NOT_A_LETTER, "") }.filter { it.isNotEmpty() }.ifEmpty { written }
        val letters = when {
            words.isEmpty() -> ""
            words.size == 1 -> graphemes(words[0]).take(2).joinToString("")
            else -> graphemes(words[0]).first() + graphemes(words[1]).first()
        }
        return letters.uppercase(Locale.ROOT)
    }

    /** What stands before a word's first letter or number. */
    private val NOT_A_LETTER = Regex("^[^\\p{L}\\p{N}]+")

    private fun graphemes(word: String): List<String> {
        val it = BreakIterator.getCharacterInstance(Locale.ROOT).apply { setText(word) }
        val out = mutableListOf<String>()
        var start = it.first()
        var end = it.next()
        while (end != BreakIterator.DONE) {
            out += word.substring(start, end)
            start = end
            end = it.next()
        }
        return out
    }

    /**
     * The tile's colours on [page] (the page behind it): a soft fill of the colour, and its initials or icon in a shade
     * of the same colour, darkened (light theme) or lightened (dark) until they read at 4.5:1 or better.
     */
    fun tile(colour: String, dark: Boolean, page: Color): ProjectTileColours {
        val base = BASE[colour] ?: BASE.getValue(COLOURS[0])
        val fill = base.copy(alpha = if (dark) 0.26f else 0.16f).compositeOver(page)
        val toward = shadeEnd(dark)
        var t = 0f
        var content = base
        while (contrast(content, fill) < AA && t < 1f) {
            t += 0.05f
            content = lerp(base, toward, t)
        }
        return ProjectTileColours(fill, content)
    }

    /** WCAG contrast of two opaque colours. */
    fun contrast(a: Color, b: Color): Float {
        val la = a.luminance()
        val lb = b.luminance()
        return (maxOf(la, lb) + 0.05f) / (minOf(la, lb) + 0.05f)
    }

    private const val AA = 4.5f
}

/** How far a tile's letters grow with the text size. */
private const val LETTERS_SCALE_MAX = 1.3f

/** A project's tile on its card (44 dp). */
internal val PROJECT_TILE_CARD: Dp = EchoTokens.Space.s40 + EchoTokens.Space.s4

/** A project's tile as the preview over the look picker (56 dp). */
internal val PROJECT_TILE_PREVIEW: Dp = EchoTokens.Space.s48 + EchoTokens.Space.s8

/** A project's tile: its icon, or its initials, on its colour (the name beside it says what it is, so no label here). */
@Composable
fun ProjectTile(project: ClientDto, modifier: Modifier = Modifier, size: Dp = EchoTokens.Component.avatarSize) {
    val c = EchoV2.colors
    val look = ProjectLook.tile(ProjectLook.colourOf(project), c.isDark, c.bgCanvas)
    Box(
        modifier.size(size).background(look.fill, RoundedCornerShape(size * 0.28f)),
        contentAlignment = Alignment.Center
    ) {
        val icon = ProjectLook.iconOf(project)
        if (icon != null) {
            Icon(icon, contentDescription = null, tint = look.content, modifier = Modifier.size(size * 0.55f))
        } else {
            // The tile keeps its size, so its letters grow with the text size only as far as they stand in it. A script with
            // tall lines (Urdu) is centred on the tile, never cut at its edge.
            val base = EchoV2.type.label.copy(fontWeight = FontWeight.SemiBold)
            val k = (LETTERS_SCALE_MAX / LocalDensity.current.fontScale).coerceAtMost(1f)
            Text(
                ProjectLook.initials(project.name, project.avatar),
                style = base.copy(
                    fontSize = base.fontSize * k,
                    lineHeight = if (base.lineHeight.isSpecified) base.lineHeight * k else base.lineHeight
                ),
                color = look.content,
                maxLines = 1,
                modifier = Modifier.wrapContentSize(unbounded = true)
            )
        }
    }
}
