package com.echoledger.mobile.core

/**
 * EchoLedger's floating windows that are Private in a call (docs/PLAN_CALL_ASSISTANT.md D2 and CA-A4), each with its own
 * Private or Visible switch ([ShareGuard]): the windows with live words, and the recording pill (with its menu), whose
 * name and clock say who the call is with. Private, a window is left out of screen shares and recordings and still shows
 * on the person's own screen.
 */
enum class LiveWindow {
    PILL,
    CAPTIONS,
    ASSIST,
    TRANSLATE;

    companion object {
        val ALL: Set<LiveWindow> = entries.toSet()
    }
}
