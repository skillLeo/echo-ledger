package com.echoledger.mobile.core

/**
 * How long the phone offers Undo before it deletes a call: the pill's Discard now, Waiting for you's Delete and Delete
 * all, and the new design's Delete on a waiting call. 8 s, as the desktop's Stop and delete. The after-call card keeps
 * its own time (DecisionPopup.DISCARDED_MS).
 */
object CallUndo {
    const val MS = 8_000L
}
