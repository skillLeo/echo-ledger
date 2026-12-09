package com.echoledger.mobile.notify

import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update

/**
 * Activity's number is the server's (UX-08), and some of what it counts changes only when background work reaches the
 * server: a call's end (the call then waits there), an upload's finish or a delete after Keep or Discard (the call no
 * longer waits). That work says so here, and the open app reads the number again ([asks]).
 */
object BadgeRefresh {
    private val asked = MutableStateFlow(0L)

    /** Goes up each time the server's count may have changed. */
    val asks: StateFlow<Long> = asked.asStateFlow()

    /** Something the server counts in Activity's number has changed. */
    fun ask() = asked.update { it + 1 }
}
