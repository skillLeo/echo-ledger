package com.echoledger.mobile.madad.agreed

import android.net.Uri
import androidx.compose.runtime.Immutable
import com.echoledger.mobile.madad.Agreed
import com.echoledger.mobile.madad.CallTexts
import com.echoledger.mobile.net.ApiException
import java.util.UUID
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow

/** What the card needs of the server, for one call. Each fails when the server cannot be reached. */
internal interface CardServer {
    /** The saved agreement of the call. Null: nothing is saved yet. */
    suspend fun saved(): SavedAgreement?

    suspend fun page(agreement: String): AgreementPage

    /** An address for the client. The same [press] gets the same one again. */
    suspend fun address(agreement: String, press: String): AgreementAddress
}

/** The way out of the app. */
internal interface CardDoor {
    /** The picture of [card], where the share sheet can read it. Null: it could not be made. */
    suspend fun picture(card: AgreementCard): Uri?

    /** Opens the share sheet. The person sends it there. False: nothing opened. */
    fun open(picture: Uri?, text: String): Boolean
}

/** What stands beside the button, by its word. */
internal enum class CardNote(val word: String) {
    /** In place of the button: the relay saves an agreement some seconds after the yes. */
    SAVING("agreed.savedFirst"),
    FAILED("agreed.failed"),
    NO_PICTURE("agreed.noPicture")
}

/** How the card stands on the screen. */
@Immutable
internal data class CardNow(val canGo: Boolean, val busy: Boolean = false, val note: CardNote? = null, val news: PageNews? = null)

/**
 * "Send the card on WhatsApp" of one call: the server's saved agreement that says what the screen says, an address for the
 * client at the press, and the picture with its text for the phone's share sheet. Nothing goes out by itself. The computer
 * does the same (desktop/src/madad/agreed/sendCard.tsx).
 *
 * What was pressed for one deal goes only while the screen still shows it. All of it is for the screen's thread.
 */
internal class CardSender(
    private val server: CardServer,
    private val door: CardDoor,
    private val texts: CallTexts,
    private val clock: () -> Long
) {
    private class Shown(val deal: DealNow, val card: AgreementCard)

    private class Press(val agreement: String, val ref: String, val at: Long)

    private val now = MutableStateFlow<CardNow?>(null)

    /** Null: there is nothing to send, so no button stands there. */
    val state: StateFlow<CardNow?> = now.asStateFlow()

    private var shown: Shown? = null
    private var saved: SavedAgreement? = null
    private var page: AgreementPage? = null
    private var press: Press? = null
    private var note: CardNote? = null
    private var busy = false
    private var looks = 0

    /**
     * What was agreed at which second. A yes to the same words again is no new version for the server: then the older one is
     * the one of the screen.
     */
    private val said = HashMap<Long, List<Any?>>()

    /**
     * The words that each saved version was found with. When a point is taken out, the time of the yes stays: then the version
     * from before still has that point, and the next one is waited for.
     */
    private val foundWith = HashMap<String, List<Any?>>()

    /** What the screen shows as agreed. Null: nothing, or there is no screen any more. */
    fun shows(deal: DealNow?) {
        if (deal == shown?.deal) return
        shown = deal?.let { one -> cardOf(one, texts)?.let { Shown(one, it) } }
        shown?.deal?.agreed?.let { agreed -> secondOf(agreed.agreedAt)?.let { said[it] = agreed.words() } }
        note = null
        tell()
    }

    /** Looks for the saved agreement and for the client's answer, until it is cancelled. */
    suspend fun follow() {
        var waits = 0
        while (true) {
            look()
            delay(if (isSaved() || waits++ >= OFTEN) LOOK_EVERY_MS else SAVE_EVERY_MS)
        }
    }

    private suspend fun look() {
        val mine = ++looks
        // Offline: what is known stays.
        orNull {
            val found = server.saved()
            if (mine != looks) return
            if (found?.agreement != saved?.agreement) page = null
            saved = found
            tell()
        }
        val agreement = saved?.agreement?.takeIf { isSaved() } ?: return
        orNull {
            val found = server.page(agreement)
            if (mine != looks) return
            page = found
            tell()
        }
    }

    /** The press. True: the share sheet is open, and the person sends it there. */
    suspend fun send(): Boolean {
        val pressed = shown ?: return false
        val agreement = saved?.agreement?.takeIf { isSaved() } ?: return false
        if (busy) return false
        busy = true
        note = null
        tell()
        var opened = false
        try {
            opened = orNull { goes(pressed, agreement) } == true
        } finally {
            busy = false
            if (!opened) note = CardNote.FAILED
            tell()
        }
        look()
        return opened
    }

    private suspend fun goes(pressed: Shown, agreement: String): Boolean {
        val address = address(agreement)
        val picture = door.picture(pressed.card)
        // Another deal, or another call, stands there by now: what was pressed for this one goes nowhere.
        if (shown !== pressed) return false
        if (picture == null) note = CardNote.NO_PICTURE
        return door.open(picture, messageText(pressed.deal, pressed.card, address.url, texts))
    }

    /** Nobody knows whether the last one was sent, so for some minutes the next press gets the same address. */
    private suspend fun address(agreement: String): AgreementAddress {
        val last = press?.takeIf { it.agreement == agreement && clock() - it.at < SAME_MS }
        if (last != null) {
            try {
                return server.address(agreement, last.ref)
            } catch (e: ApiException) {
                if (e.code != TAKEN_BACK) throw e
            }
        }
        val new = Press(agreement, UUID.randomUUID().toString(), clock()).also { press = it }
        return server.address(agreement, new.ref)
    }

    private fun isSaved(): Boolean {
        val words = shown?.deal?.agreed?.words() ?: return false
        val card = saved?.takeIf { !it.takenBack } ?: return false
        val at = secondOf(card.agreedAt) ?: return false
        val isOfNow = at == secondOf(shown?.deal?.agreed?.agreedAt) || said[at] == words
        return isOfNow && foundWith.getOrPut(card.agreement) { words } == words
    }

    private fun tell() {
        val deal = shown?.deal?.agreed
        val gone = saved?.takenBack == true && deal != null && secondOf(saved?.agreedAt) == secondOf(deal.agreedAt)
        now.value = when {
            deal == null || gone -> null
            isSaved() -> CardNow(canGo = true, busy, note, page?.news())
            else -> CardNow(canGo = false, note = CardNote.SAVING)
        }
    }

    /**
     * What both said yes to. A point that nobody said a value for comes and goes with the file, and is on no card and in no
     * saved version.
     */
    private fun Agreed.words(): List<Any?> = items.mapNotNull { item -> item.deal?.let { Triple(item.id, item.topic.names, it.value) } }

    /** Nothing about a failure is kept or written down: its text could hold what the server sent. */
    private inline fun <T> orNull(ask: () -> T): T? = try {
        ask()
    } catch (e: CancellationException) {
        throw e
    } catch (_: Exception) {
        null
    }

    internal companion object {
        const val SAVE_EVERY_MS = 4_000L
        const val LOOK_EVERY_MS = 60_000L
        private const val OFTEN = 15

        /** The server gives the address of a press again for 15 minutes. */
        const val SAME_MS = 10 * 60_000L
        private const val TAKEN_BACK = "link_taken_back"
    }
}
