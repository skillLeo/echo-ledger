package com.echoledger.mobile.net

import com.echoledger.mobile.data.LocalRecording

/**
 * A call that is over goes to the file our user picked for it while it ran, by the rules of the computer (madad/filing.rs):
 *
 * - Nobody else can see that file: it goes there, without a question. Somebody can, or nobody can say: it goes where it would
 *   have gone without a pick, and our user files it by hand.
 * - Each try to send it looks again, for the file may have been shared since.
 * - What our user filed by hand meanwhile stays where they put it.
 *
 * A recording never waits for its filing: only what would stop its upload as well stops this.
 */
internal object PickedFile {
    /** [rec] with the place it is sent to now. What the phone keeps of it does not change. */
    suspend fun placed(api: ApiClient, rec: LocalRecording): LocalRecording {
        val file = rec.pickedFile ?: return rec
        if (file == rec.clientId) return rec
        // Its captions opened a session, and that one can be filed on every device. Not there any more: the upload finds out.
        rec.serverSessionId?.let { session ->
            val there = answered { api.sessionDetail(session) }
            if (there != null && there.client?.id != rec.clientId) return rec.copy(clientId = there.client?.id)
        }
        return if (answered { api.onlyMine(file) } == true) rec.copy(clientId = file) else rec
    }

    /** Null: the server did not say. No network stops the upload too. */
    private suspend fun <T> answered(ask: suspend () -> T): T? = try {
        ask()
    } catch (e: ApiException) {
        null
    }
}
