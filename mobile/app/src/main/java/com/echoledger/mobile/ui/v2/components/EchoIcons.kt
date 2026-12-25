package com.echoledger.mobile.ui.v2.components

import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.ArrowBack
import androidx.compose.material.icons.automirrored.outlined.DriveFileMove
import androidx.compose.material.icons.automirrored.outlined.HelpOutline
import androidx.compose.material.icons.automirrored.outlined.KeyboardArrowLeft
import androidx.compose.material.icons.automirrored.outlined.KeyboardArrowRight
import androidx.compose.material.icons.automirrored.outlined.Label
import androidx.compose.material.icons.automirrored.outlined.Logout
import androidx.compose.material.icons.automirrored.outlined.Notes
import androidx.compose.material.icons.automirrored.outlined.PhoneCallback
import androidx.compose.material.icons.automirrored.outlined.PhoneMissed
import androidx.compose.material.icons.automirrored.outlined.Send
import androidx.compose.material.icons.automirrored.outlined.Sort
import androidx.compose.material.icons.outlined.AccountCircle
import androidx.compose.material.icons.outlined.Add
import androidx.compose.material.icons.outlined.AddCircleOutline
import androidx.compose.material.icons.outlined.AllInclusive
import androidx.compose.material.icons.outlined.AlternateEmail
import androidx.compose.material.icons.outlined.Archive
import androidx.compose.material.icons.outlined.ArrowUpward
import androidx.compose.material.icons.outlined.AudioFile
import androidx.compose.material.icons.outlined.BookmarkBorder
import androidx.compose.material.icons.outlined.BusinessCenter
import androidx.compose.material.icons.outlined.Call
import androidx.compose.material.icons.outlined.Check
import androidx.compose.material.icons.outlined.Close
import androidx.compose.material.icons.outlined.ClosedCaption
import androidx.compose.material.icons.outlined.ContentCopy
import androidx.compose.material.icons.outlined.CreateNewFolder
import androidx.compose.material.icons.outlined.CreditCard
import androidx.compose.material.icons.outlined.DataUsage
import androidx.compose.material.icons.outlined.DeleteOutline
import androidx.compose.material.icons.outlined.Description
import androidx.compose.material.icons.outlined.Devices
import androidx.compose.material.icons.outlined.DevicesOther
import androidx.compose.material.icons.outlined.Dns
import androidx.compose.material.icons.outlined.Drafts
import androidx.compose.material.icons.outlined.DragHandle
import androidx.compose.material.icons.outlined.Edit
import androidx.compose.material.icons.outlined.ErrorOutline
import androidx.compose.material.icons.outlined.FileDownload
import androidx.compose.material.icons.outlined.FileUpload
import androidx.compose.material.icons.outlined.FilterAlt
import androidx.compose.material.icons.outlined.FilterList
import androidx.compose.material.icons.outlined.Fingerprint
import androidx.compose.material.icons.outlined.Flag
import androidx.compose.material.icons.outlined.FolderOpen
import androidx.compose.material.icons.outlined.FolderShared
import androidx.compose.material.icons.outlined.FormatSize
import androidx.compose.material.icons.outlined.Forum
import androidx.compose.material.icons.outlined.Forward10
import androidx.compose.material.icons.outlined.GraphicEq
import androidx.compose.material.icons.outlined.Groups
import androidx.compose.material.icons.outlined.Headset
import androidx.compose.material.icons.outlined.HealthAndSafety
import androidx.compose.material.icons.outlined.Home
import androidx.compose.material.icons.outlined.Image
import androidx.compose.material.icons.outlined.Inbox
import androidx.compose.material.icons.outlined.Info
import androidx.compose.material.icons.outlined.Key
import androidx.compose.material.icons.outlined.KeyboardArrowDown
import androidx.compose.material.icons.outlined.KeyboardArrowUp
import androidx.compose.material.icons.outlined.KeyboardVoice
import androidx.compose.material.icons.outlined.Language
import androidx.compose.material.icons.outlined.Laptop
import androidx.compose.material.icons.outlined.Link
import androidx.compose.material.icons.outlined.Lock
import androidx.compose.material.icons.outlined.ManageAccounts
import androidx.compose.material.icons.outlined.MarkChatUnread
import androidx.compose.material.icons.outlined.Mic
import androidx.compose.material.icons.outlined.MicExternalOn
import androidx.compose.material.icons.outlined.MicOff
import androidx.compose.material.icons.outlined.MobileFriendly
import androidx.compose.material.icons.outlined.MoreHoriz
import androidx.compose.material.icons.outlined.MoreVert
import androidx.compose.material.icons.outlined.MoveToInbox
import androidx.compose.material.icons.outlined.Notifications
import androidx.compose.material.icons.outlined.Palette
import androidx.compose.material.icons.outlined.Password
import androidx.compose.material.icons.outlined.Pause
import androidx.compose.material.icons.outlined.Person
import androidx.compose.material.icons.outlined.PlayArrow
import androidx.compose.material.icons.outlined.Policy
import androidx.compose.material.icons.outlined.PushPin
import androidx.compose.material.icons.outlined.QuestionAnswer
import androidx.compose.material.icons.outlined.RadioButtonChecked
import androidx.compose.material.icons.outlined.RadioButtonUnchecked
import androidx.compose.material.icons.outlined.Refresh
import androidx.compose.material.icons.outlined.RemoveCircleOutline
import androidx.compose.material.icons.outlined.Replay10
import androidx.compose.material.icons.outlined.RestoreFromTrash
import androidx.compose.material.icons.outlined.Search
import androidx.compose.material.icons.outlined.SelectAll
import androidx.compose.material.icons.outlined.Sensors
import androidx.compose.material.icons.outlined.Settings
import androidx.compose.material.icons.outlined.Share
import androidx.compose.material.icons.outlined.Shield
import androidx.compose.material.icons.outlined.Smartphone
import androidx.compose.material.icons.outlined.Spellcheck
import androidx.compose.material.icons.outlined.SportsEsports
import androidx.compose.material.icons.outlined.StarOutline
import androidx.compose.material.icons.outlined.Stop
import androidx.compose.material.icons.outlined.StopScreenShare
import androidx.compose.material.icons.outlined.Storefront
import androidx.compose.material.icons.outlined.Support
import androidx.compose.material.icons.outlined.Sync
import androidx.compose.material.icons.outlined.Translate
import androidx.compose.material.icons.outlined.Tv
import androidx.compose.material.icons.outlined.Unarchive
import androidx.compose.material.icons.outlined.VerifiedUser
import androidx.compose.material.icons.outlined.Videocam
import androidx.compose.material.icons.outlined.Visibility
import androidx.compose.material.icons.outlined.Wallpaper
import androidx.compose.material.icons.outlined.WarningAmber
import androidx.compose.material.icons.outlined.WorkspacePremium
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.graphics.vector.PathData
import androidx.compose.ui.graphics.vector.VectorGroup
import androidx.compose.ui.graphics.vector.VectorPath

/**
 * The one icon family of the v2 screens: Material Symbols, outlined, monochrome, mapped by the design system's names.
 * Icons take the text colour of where they sit; there are no coloured icon tiles. Only directional icons mirror in
 * right-to-left (back); media controls, checkmarks and clocks never do.
 */
object EchoIcons {
    val Search: ImageVector get() = Icons.Outlined.Search

    /** Back to top (v2.1 UX-25). */
    val BackToTop: ImageVector get() = Icons.Outlined.ArrowUpward
    val Close: ImageVector get() = Icons.Outlined.Close
    val Back: ImageVector get() = Icons.AutoMirrored.Outlined.ArrowBack
    val More: ImageVector get() = Icons.Outlined.MoreVert

    /** The bottom bar's More (2.0.0-cg): the tabs not on the bar, and Edit bottom bar. */
    val MoreTabs: ImageVector get() = Icons.Outlined.MoreHoriz

    /** A row's handle for dragging it to another place (Settings › Bottom bar). */
    val DragHandle: ImageVector get() = Icons.Outlined.DragHandle

    /** Put on the bar; [Shrink] takes off it. */
    val AddTo: ImageVector get() = Icons.Outlined.AddCircleOutline
    val Check: ImageVector get() = Icons.Outlined.Check
    val Expand: ImageVector get() = Icons.Outlined.KeyboardArrowDown
    val Error: ImageVector get() = Icons.Outlined.ErrorOutline

    // Sources
    val PhoneCall: ImageVector get() = Icons.Outlined.Call
    val WhatsApp: ImageVector get() = Icons.Outlined.Forum
    val WhatsAppBusiness: ImageVector get() = Icons.Outlined.Storefront
    val Meeting: ImageVector get() = Icons.Outlined.Videocam

    /** Audio only (a recording kept as sound, no transcript): the audio file, apart from the voice note's microphone (DES-07). */
    val AudioOnly: ImageVector get() = Icons.Outlined.AudioFile

    // DES-07: a voice note is the hand-held microphone, apart from the microphone setting's (Mic).
    val VoiceNote: ImageVector get() = Icons.Outlined.MicExternalOn

    // Actions
    val Record: ImageVector get() = Icons.Outlined.RadioButtonChecked
    val Play: ImageVector get() = Icons.Outlined.PlayArrow
    val Pause: ImageVector get() = Icons.Outlined.Pause
    val Back10: ImageVector get() = Icons.Outlined.Replay10
    val Forward10: ImageVector get() = Icons.Outlined.Forward10
    val Share: ImageVector get() = Icons.Outlined.Share
    val Transcribe: ImageVector get() = Icons.AutoMirrored.Outlined.Notes
    val Ask: ImageVector get() = Icons.Outlined.QuestionAnswer
    val Moment: ImageVector get() = Icons.Outlined.BookmarkBorder

    val Move: ImageVector get() = Icons.AutoMirrored.Outlined.DriveFileMove
    val Delete: ImageVector get() = Icons.Outlined.DeleteOutline
    val Folder: ImageVector get() = Icons.Outlined.FolderOpen
    val Label: ImageVector get() = Icons.AutoMirrored.Outlined.Label
    val Sort: ImageVector get() = Icons.AutoMirrored.Outlined.Sort
    val Keep: ImageVector get() = Icons.Outlined.AllInclusive

    /** Delete with plan (no longer kept forever): Keep forever's sign crossed out (PIN-01). */
    val KeepOff: ImageVector by lazy { slashed(Icons.Outlined.AllInclusive, "KeepOff") }
    val Rename: ImageVector get() = Icons.Outlined.Edit
    val Sync: ImageVector get() = Icons.Outlined.Sync
    val Export: ImageVector get() = Icons.Outlined.FileDownload
    val SelectAll: ImageVector get() = Icons.Outlined.SelectAll

    /** Unpin: the pin crossed out, so a pinned recording never offers the same pin again (PIN-01). */
    val Unpin: ImageVector by lazy { slashed(Icons.Outlined.PushPin, "Unpin") }
    val Unfold: ImageVector get() = Icons.AutoMirrored.Outlined.KeyboardArrowRight
    val SignOut: ImageVector get() = Icons.AutoMirrored.Outlined.Logout
    val Captions: ImageVector get() = Icons.Outlined.ClosedCaption

    /** A recording's screen moments (the Screens strip, a Library row's count). */
    val Screens: ImageVector get() = Icons.Outlined.Image
    val Previous: ImageVector get() = Icons.AutoMirrored.Outlined.KeyboardArrowLeft
    val Next: ImageVector get() = Icons.AutoMirrored.Outlined.KeyboardArrowRight
    val Add: ImageVector get() = Icons.Outlined.Add
    val Pin: ImageVector get() = Icons.Outlined.PushPin
    val Todo: ImageVector get() = Icons.Outlined.RadioButtonUnchecked
    val Restore: ImageVector get() = Icons.Outlined.RestoreFromTrash

    // Navigation
    val Home: ImageVector get() = Icons.Outlined.Home
    val Library: ImageVector get() = Icons.Outlined.GraphicEq
    val Live: ImageVector get() = Icons.Outlined.Sensors
    val Settings: ImageVector get() = Icons.Outlined.Settings
    val Empty: ImageVector get() = Icons.Outlined.Inbox
    val Projects: ImageVector get() = Icons.Outlined.FolderOpen
    val Bell: ImageVector get() = Icons.Outlined.Notifications

    /** A warning (Activity's unusual use: the only sign of what it is). */
    val Warning: ImageVector get() = Icons.Outlined.WarningAmber
    val Stop: ImageVector get() = Icons.Outlined.Stop
    val Mic: ImageVector get() = Icons.Outlined.Mic
    val MicOff: ImageVector get() = Icons.Outlined.MicOff

    /** Important (the Library's Important, a row's mark, Mark as important): the star, as on the desktop and the web. */
    val Important: ImageVector get() = Icons.Outlined.StarOutline

    /** Not important: the star crossed out (PIN-01). */
    val NotImportant: ImageVector by lazy { slashed(Icons.Outlined.StarOutline, "NotImportant") }
    val Dictation: ImageVector get() = Icons.Outlined.KeyboardVoice
    val Translate: ImageVector get() = Icons.Outlined.Translate

    /** Call Assistant, its tab and its buttons (D1): a headset, outlined; never a sparkle on an assistant surface. */
    val Assist: ImageVector get() = Icons.Outlined.Headset

    /** The Interviews choice of the first-day question: a briefcase. */
    val Interviews: ImageVector get() = Icons.Outlined.BusinessCenter

    /**
     * An AI answer's thumbs (the chosen one in the accent, on its soft circle) and Report this answer: the desktop's
     * outline thumbs (Lucide "thumbs-up" and "thumbs-down").
     */
    val GoodAnswer: ImageVector by lazy {
        lucide(
            "ThumbsUp",
            "M7 10v12",
            "M15 5.88 14 10h5.83a2 2 0 0 1 1.92 2.56l-2.33 8A2 2 0 0 1 17.5 22H4a2 2 0 0 1-2-2v-8a2 2 0 0 1 2-2h2.76a2 2 0 0 0 " +
                "1.79-1.11L12 2a3.13 3.13 0 0 1 3 3.88Z"
        )
    }

    val BadAnswer: ImageVector by lazy {
        lucide(
            "ThumbsDown",
            "M17 14V2",
            "M9 18.12 10 14H4.17a2 2 0 0 1-1.92-2.56l2.33-8A2 2 0 0 1 6.5 2H20a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2h-2.76a2 2 0 0 0 " +
                "-1.79 1.11L12 22a3.13 3.13 0 0 1-3-3.88Z"
        )
    }
    val Report: ImageVector get() = Icons.Outlined.Flag
    val Upload: ImageVector get() = Icons.Outlined.FileUpload
    val Missed: ImageVector get() = Icons.AutoMirrored.Outlined.PhoneMissed

    // Settings groups
    val Palette: ImageVector get() = Icons.Outlined.Palette
    val Language: ImageVector get() = Icons.Outlined.Language
    val TextSize: ImageVector get() = Icons.Outlined.FormatSize
    val Wallpaper: ImageVector get() = Icons.Outlined.Wallpaper
    val Lock: ImageVector get() = Icons.Outlined.Lock
    val Privacy: ImageVector get() = Icons.Outlined.Shield
    val Account: ImageVector get() = Icons.Outlined.AccountCircle
    val Help: ImageVector get() = Icons.AutoMirrored.Outlined.HelpOutline
    val Info: ImageVector get() = Icons.Outlined.Info
    val Health: ImageVector get() = Icons.Outlined.HealthAndSafety
    val Devices: ImageVector get() = Icons.Outlined.Devices

    /** Storage: a drive, the desktop's icon (Lucide "hard-drive"), drawn in the same weight as the outlined family. */
    val Storage: ImageVector by lazy { hardDrive() }

    /** The server's own problem (Activity's server_problem, UX-08). */
    val Server: ImageVector get() = Icons.Outlined.Dns
    val Plan: ImageVector get() = Icons.Outlined.WorkspacePremium

    /** This month's minutes (the usage meter, v2.1 UX-16). */
    val Usage: ImageVector get() = Icons.Outlined.DataUsage
    val Words: ImageVector get() = Icons.Outlined.Spellcheck
    val Key: ImageVector get() = Icons.Outlined.Key
    val Games: ImageVector get() = Icons.Outlined.SportsEsports
    val Videos: ImageVector get() = Icons.Outlined.Tv

    // Settings (docs/v2/DESIGN_SYSTEM.md "Settings icons", tokens/icons/settings.json): one glyph per meaning, so a group
    // never repeats its pages' glyphs (Recording vs Microphone & audio vs Voice notes).
    val SettingsRecording: ImageVector get() = Icons.Outlined.RadioButtonChecked
    val SettingsTranscription: ImageVector get() = Icons.Outlined.Description
    val SettingsAccount: ImageVector get() = Icons.Outlined.Person

    // DES-07: this phone, checked; apart from the ticked circle of a done step or a ready state.
    val SettingsSetup: ImageVector get() = Icons.Outlined.MobileFriendly
    val SettingsAbout: ImageVector get() = Icons.Outlined.Support
    val SettingsVoice: ImageVector get() = Icons.Outlined.GraphicEq
    val SettingsLanguage: ImageVector get() = Icons.Outlined.Translate
    val SettingsProfile: ImageVector get() = Icons.Outlined.ManageAccounts
    val SettingsPlan: ImageVector get() = Icons.Outlined.CreditCard
    val SettingsPolicy: ImageVector get() = Icons.Outlined.Policy

    /** A person's avatar when there is no name to take initials from (never a "?"). */
    val Person: ImageVector get() = Icons.Outlined.Person

    /** Auto-record calls (the Record sheet); mirrors in right to left. */
    val AutoRecordCalls: ImageVector get() = Icons.AutoMirrored.Outlined.PhoneCallback

    /** A recording made on a computer (the source mark's device badge). */
    val DeviceComputer: ImageVector get() = Icons.Outlined.Laptop

    /** A recording made on the web (the source mark's device badge). */
    val DeviceWeb: ImageVector get() = Icons.Outlined.Language

    /** A recording made on a phone (the source mark's device badge): the phone itself, not a handset. */
    val DevicePhone: ImageVector get() = Icons.Outlined.Smartphone

    /** Sign-in & security's own rows (UX-16): each its own icon, none shared with another row of Account & plan. */
    val SignInEmail: ImageVector get() = Icons.Outlined.AlternateEmail
    val SignInPassword: ImageVector get() = Icons.Outlined.Password
    val SignInTwoStep: ImageVector get() = Icons.Outlined.VerifiedUser
    val SignInMethods: ImageVector get() = Icons.Outlined.Fingerprint
    val SignInSessions: ImageVector get() = Icons.Outlined.DevicesOther

    /** The Inbox smart folder: recordings in no project. */
    val Inbox: ImageVector get() = Icons.Outlined.Inbox

    /** The Imported smart folder. */
    val Imported: ImageVector get() = Icons.Outlined.FileDownload

    /** Shared with me: what teammates sent. */
    val SharedWithMe: ImageVector get() = Icons.Outlined.FolderShared

    /** A request link (Request files). */
    val Link: ImageVector get() = Icons.Outlined.Link

    /** Request files: the tray with an arrow going in (the desktop's RequestFilesIcon), apart from a link's own icon. */
    val RequestFiles: ImageVector get() = Icons.Outlined.MoveToInbox

    /** Send to a teammate (mirrors in right-to-left, as the desktop's). */
    val Send: ImageVector get() = Icons.AutoMirrored.Outlined.Send

    /** Archive a project: the box (UX-09). */
    val Archive: ImageVector get() = Icons.Outlined.Archive

    /** Unarchive: the box with the arrow out. */
    val Unarchive: ImageVector get() = Icons.Outlined.Unarchive

    /** New folder inside a project. */
    val NewFolder: ImageVector get() = Icons.Outlined.CreateNewFolder

    /** A group meeting app (Teams). */
    val Groups: ImageVector get() = Icons.Outlined.Groups

    /** Shrink the recording pill to a dot. */
    val Shrink: ImageVector get() = Icons.Outlined.RemoveCircleOutline

    /** Hide EchoLedger's floating windows (before a screen share). */
    val HideWindows: ImageVector get() = Icons.Outlined.StopScreenShare

    /** A live-words window's header switch (CA-A4): 🔒 Private (left out of screen shares) and 👁 Visible in them. */
    val PrivateWindow: ImageVector get() = Icons.Outlined.Lock
    val VisibleWindow: ImageVector get() = Icons.Outlined.Visibility

    /** Copy one detail (a payment detail, a reference). */
    val Copy: ImageVector get() = Icons.Outlined.ContentCopy

    /** Library's [Filters n]. */
    val Filters: ImageVector get() = Icons.Outlined.FilterList

    /** One of My views (a saved filter set). */
    val SavedView: ImageVector get() = Icons.Outlined.FilterAlt

    /** Library › Unread. */
    val Unread: ImageVector get() = Icons.Outlined.MarkChatUnread

    /** Mark as read: the open envelope (the desktop's MailOpenIcon). */
    val Read: ImageVector get() = Icons.Outlined.Drafts

    /** Restore and Retry (the desktop's RefreshIcon). */
    val Refresh: ImageVector get() = Icons.Outlined.Refresh

    /** An open group folds up again. */
    val Collapse: ImageVector get() = Icons.Outlined.KeyboardArrowUp
}

/**
 * [base] crossed out, the way Material's own "…_off" icons are drawn: a slash from the top-left corner to the bottom-right
 * one, in the icon's own ink, with a clear gap on each side so it still reads at 16 dp. The side of an on/off action that
 * undoes a state shows it (Unpin, Not important, Delete with plan).
 */
internal fun slashed(base: ImageVector, name: String): ImageVector {
    val w = base.viewportWidth
    val h = base.viewportHeight
    val unit = w / ICON_GRID
    val gap = SLASH_BAND * unit
    val inset = SLASH_INSET * unit
    val builder = ImageVector.Builder(name, base.defaultWidth, base.defaultHeight, w, h, autoMirror = base.autoMirror)
    // The icon, cut away along the slash: drawn only in the triangle above the band and the one below it.
    builder.addGroup(
        name = "cut",
        clipPathData = PathData {
            moveTo(gap, 0f)
            lineTo(w, 0f)
            lineTo(w, h - gap)
            close()
            moveTo(0f, gap)
            lineTo(0f, h)
            lineTo(w - gap, h)
            close()
        }
    )
    copyInto(builder, base.root)
    builder.clearGroup()
    builder.addPath(
        PathData {
            moveTo(inset, inset)
            lineTo(w - inset, h - inset)
        },
        stroke = firstInk(base.root),
        strokeLineWidth = SLASH_WIDTH * unit,
        strokeLineCap = StrokeCap.Round
    )
    return builder.build()
}

/** The brush the icon draws with (Material's icons are one colour, tinted where they are shown). */
private fun firstInk(group: VectorGroup): androidx.compose.ui.graphics.Brush? {
    for (node in group) {
        when (node) {
            is VectorPath -> (node.fill ?: node.stroke)?.let { return it }
            is VectorGroup -> firstInk(node)?.let { return it }
        }
    }
    return null
}

private fun copyInto(builder: ImageVector.Builder, group: VectorGroup) {
    for (node in group) {
        when (node) {
            is VectorPath -> builder.addPath(
                node.pathData,
                node.pathFillType,
                node.name,
                node.fill,
                node.fillAlpha,
                node.stroke,
                node.strokeAlpha,
                node.strokeLineWidth,
                node.strokeLineCap,
                node.strokeLineJoin,
                node.strokeLineMiter,
                node.trimPathStart,
                node.trimPathEnd,
                node.trimPathOffset
            )

            is VectorGroup -> {
                builder.addGroup(
                    node.name,
                    node.rotation,
                    node.pivotX,
                    node.pivotY,
                    node.scaleX,
                    node.scaleY,
                    node.translationX,
                    node.translationY,
                    node.clipPathData
                )
                copyInto(builder, node)
                builder.clearGroup()
            }
        }
    }
}

/** Material's 24-unit icon grid; the slash's measures below are in its units. */
private const val ICON_GRID = 24f
private const val SLASH_WIDTH = 2f
private const val SLASH_INSET = 3f

/** Half the cut-away band along the slash, measured along an edge: the slash's half width and a gap beside it. */
private const val SLASH_BAND = 2.8f

/** Lucide's stroke, in grid units. */
private const val LUCIDE_STROKE = 2f

/**
 * Lucide's "hard-drive" (the desktop's storage icon) on the 24 dp grid: a 2-unit stroke with round ends, which matches
 * the outlined icons' weight. One ink, tinted where it is shown.
 */
private fun hardDrive(): ImageVector = lucide(
    "HardDrive",
    "M22 12H2",
    "M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z",
    "M6 16h.01",
    "M10 16h.01"
)

/** A Lucide icon ([paths], its SVG path data) on the 24 dp grid, in the outlined family's size and ink. */
private fun lucide(name: String, vararg paths: String): ImageVector {
    // The size and the ink come from a Material outlined icon, so it sits and tints like the rest.
    val base = Icons.Outlined.Info
    val ink = firstInk(base.root)
    val builder = ImageVector.Builder(name, base.defaultWidth, base.defaultHeight, ICON_GRID, ICON_GRID)
    paths.forEach { d ->
        builder.addPath(
            androidx.compose.ui.graphics.vector.addPathNodes(d),
            stroke = ink,
            strokeLineWidth = LUCIDE_STROKE,
            strokeLineCap = StrokeCap.Round,
            strokeLineJoin = androidx.compose.ui.graphics.StrokeJoin.Round
        )
    }
    return builder.build()
}
