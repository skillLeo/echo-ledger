package com.echoledger.mobile.core

/**
 * EchoLedger's floating windows with live words (docs/PLAN_CALL_ASSISTANT.md CA-A4), each with its own Private or Visible
 * switch in its header ([ShareGuard]): Private, it is left out of screen shares and recordings and still shows on the
 * person's own screen.
 */
enum class LiveWindow {
    CAPTIONS,
    ASSIST,
    TRANSLATE;

    companion object {
        val ALL: Set<LiveWindow> = entries.toSet()
    }
}
