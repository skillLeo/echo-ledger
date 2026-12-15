package com.echoledger.mobile.overlay

/**
 * No ghost pills (PILL-01, PILL-08): while the pill shows, it asks once a second whether a recording is under way. After
 * [misses] answers in a row with none (and nothing being saved), the pill closes. A recording or a save starts the count
 * again. Pure: the window asks [check] from its own clock.
 */
internal class PillWatchdog(private val misses: Int = MISSES) {
    private var count = 0

    /** One look: true when the pill should close now. */
    fun check(recording: Boolean, saving: Boolean): Boolean {
        if (recording || saving) {
            count = 0
            return false
        }
        count++
        return count >= misses
    }

    /** The pill opened (again): nothing counted yet. */
    fun reset() {
        count = 0
    }

    companion object {
        /** Three looks a second apart. */
        const val MISSES = 3

        /** How often the pill looks. */
        const val EVERY_MS = 1_000L
    }
}
