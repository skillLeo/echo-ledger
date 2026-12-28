package com.echoledger.mobile.ui.v2.shell

/**
 * The interface flags of `GET /api/config` (contract 2.0.0-a, docs/API.md "Interface flags"): [flags] is `ui_flags`,
 * [classic] is `ui_classic`. A flag missing from the answer (an older server) is off, except card v2 ([cardV2]), and a
 * flag the app doesn't know is ignored. The person's own [design] choice (DesignChoice: "Try the new design", "Switch back to classic") comes first:
 * the new design turns every phone `ui_v2.*` screen on, classic turns them all off (`live_assist` is unaffected).
 */
data class UiFlags(
    val flags: Map<String, Boolean> = emptyMap(),
    val classic: Boolean = false,
    val design: Design? = DesignChoice.current,
    /** The server's `ui_design` (2.0.0-g): which switch it offers; null on an older server. */
    val server: com.echoledger.mobile.data.UiDesignDto? = null
) {
    fun isOn(key: String): Boolean {
        when (design) {
            Design.V2 -> if (key in PHONE_V2) return true
            Design.Classic -> if (key.startsWith(V2_PREFIX)) return false
            null -> Unit
        }
        if (classic && key.startsWith(V2_PREFIX)) return false
        return flags[key] == true
    }

    /** The person is on the classic screens by their own choice. */
    val chosenClassic: Boolean get() = design == Design.Classic || (design == null && classic)

    val shell: Boolean get() = isOn(SHELL)
    val library: Boolean get() = isOn(LIBRARY)
    val settings: Boolean get() = isOn(SETTINGS)

    /**
     * Settings shows "Switch back to classic" while this phone shows the new design by choice, or while the server
     * says so (`can_switch_back`; an older server: while any `ui_v2.*` flag is on, or after they chose classic).
     */
    val offersClassicSwitch: Boolean
        get() = design == Design.V2 || (server?.canSwitchBack ?: (classic || KNOWN_V2.any { flags[it] == true }))

    companion object {
        const val V2_PREFIX = "ui_v2."
        const val SHELL = "ui_v2.shell"
        const val HOME = "ui_v2.home"
        const val LIBRARY = "ui_v2.library"
        const val RECORDING_CONTROLS = "ui_v2.recording_controls"
        const val AFTER_CALL = "ui_v2.after_call"
        const val LIVE = "ui_v2.live"
        const val ASK = "ui_v2.ask"
        const val SETTINGS = "ui_v2.settings"
        const val SETUP_HEALTH = "ui_v2.setup_health"
        const val LIVE_ASSIST = "live_assist"

        /** Call Assistant's card v2 (CA-A2, V23-10): Natural first, three chips and Help me now, everything else in ⋯. */
        const val CARD_V2 = "ca_card_v2"

        /**
         * Card v2 is the card for everyone from launch: the classic card is only the fallback while the server says
         * `ca_card_v2` is off (`false`). Before the flags come (and from a server that doesn't send it) it is card v2.
         */
        fun cardV2(flags: Map<String, Boolean>): Boolean = flags[CARD_V2] != false

        /** Screen help on card v2 (CA-C1, V23-28): Look at screen with Android's own consent each time, off by default. */
        const val SCREEN_HELP = "ca_screen_help"

        /** Request messages (2.0.0-cc, plans/REQUEST_MESSAGES.md): a link's message settings and its Submissions. */
        const val REQUEST_MESSAGES = "request_messages"

        /** The redesigned Projects (2.0.0-cd, plans/PROJECTS_REDESIGN.md): cards, project looks and the new menu. Off by default. */
        const val PROJECTS_V2 = "projects_v2"

        /**
         * The rows' one menu (owner, 24 Dec 2026; plans/ROW_MENU.md): a long press opens it where the finger is, the
         * rows show their state (pin, unread, star, label dots) and Select starts choosing several. Off by default.
         */
        const val ROW_MENU_V2 = "row_menu_v2"

        /**
         * Default labels and the full label editor (2.0.0-ce, plans/LABELS.md): icons, 12 colours and grey, names up to
         * 30 letters, at most 100, Undo after Delete on every device. Off by default.
         */
        const val LABELS_V2 = "labels_v2"

        /** The call window (docs/MADAD_CONTRACT.md): a recorded call gets its record, its checks and its own screen. Off by default. */
        const val CALL_WINDOW = "md_window"

        /** The page after a call (docs/MADAD_API.md, AG-13): What now, Check, Send and the answer. Off by default. */
        const val CALL_PAGE = "md_page"

        const val ADMIN = "ui_v2.admin"
        const val WEBSITE = "ui_v2.website"

        /** The phone's own redesigned screens: all of them on with the new design. */
        val PHONE_V2 = setOf(SHELL, HOME, LIBRARY, RECORDING_CONTROLS, AFTER_CALL, LIVE, ASK, SETTINGS, SETUP_HEALTH)

        /** The `ui_v2.*` names of contract 2.0.0-a; an unknown name never counts. */
        val KNOWN_V2 = setOf(SHELL, HOME, LIBRARY, RECORDING_CONTROLS, AFTER_CALL, LIVE, ASK, SETTINGS, SETUP_HEALTH, ADMIN, WEBSITE)

        val Off = UiFlags(design = null)
    }
}

/**
 * Holds the flags a screen opened with. A change from the server applies on the next screen the person opens, never in
 * the middle of a recording (docs/API.md): [screenOpened] takes the newest flags unless a recording is running. The
 * first screen of an app opened in the middle of one (from the recording's notification, or built again because the
 * phone was turned) has nothing to change yet: it takes them too, or it would show the classic look until the
 * recording ends (BW-104).
 */
class UiFlagLatch(initial: UiFlags = UiFlags.Off) {
    var current: UiFlags = initial
        private set
    private var waiting: UiFlags? = null

    /** Whether a screen was drawn with flags that were read: from then on a recording keeps them as they are. */
    private var drawn = false

    /** The server answered with [flags]; they wait for the next screen. */
    fun offer(flags: UiFlags) {
        waiting = flags.takeIf { it != current }
    }

    /**
     * A screen is opening: apply waiting flags, but after the first screen not while [recording]. [read]: whether the
     * flags kept on the phone have been read yet (before that only the splash shows). Returns the flags to draw it with.
     */
    fun screenOpened(recording: Boolean, read: Boolean = true): UiFlags {
        if (!recording || !drawn) {
            waiting?.let { current = it }
            waiting = null
        }
        if (read) drawn = true
        return current
    }
}
