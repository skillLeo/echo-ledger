package com.echoledger.mobile.madad.call

import android.content.Context
import android.os.SystemClock
import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.madad.CallTexts
import com.echoledger.mobile.madad.agreed.CardSender
import com.echoledger.mobile.madad.agreed.CardServer
import com.echoledger.mobile.madad.agreed.SavedAgreement
import com.echoledger.mobile.madad.agreed.ShareDoor
import com.echoledger.mobile.madad.ear.EarCaptions
import com.echoledger.mobile.madad.ear.EarDoor
import com.echoledger.mobile.madad.ear.EarLanguages
import com.echoledger.mobile.madad.ear.EarSide
import com.echoledger.mobile.madad.ear.EarTickets
import com.echoledger.mobile.madad.ear.FirstEar
import com.echoledger.mobile.madad.ear.LibraryEar
import com.echoledger.mobile.madad.ear.ReportedUsage
import com.echoledger.mobile.madad.ear.SideLanguages
import com.echoledger.mobile.madad.ear.StreamerStream
import com.echoledger.mobile.madad.keeper.CallTime
import com.echoledger.mobile.madad.keeper.Keeper
import com.echoledger.mobile.madad.keeper.KeptCall
import com.echoledger.mobile.madad.keeper.KeptMessage
import com.echoledger.mobile.madad.keeper.Leaves
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.madad.keeper.ToRelay
import com.echoledger.mobile.madad.keeper.Watcher
import com.echoledger.mobile.madad.people.SpeakAnswer
import com.echoledger.mobile.madad.relay.CallNews as RelayNews
import com.echoledger.mobile.madad.relay.CallRelay
import com.echoledger.mobile.madad.relay.Choice
import com.echoledger.mobile.madad.relay.Networks
import com.echoledger.mobile.madad.relay.PhoneNetworks
import com.echoledger.mobile.madad.relay.Picked
import com.echoledger.mobile.madad.relay.RelayTalk
import com.echoledger.mobile.madad.relay.ServerTickets
import com.echoledger.mobile.madad.sound.CallSound
import com.echoledger.mobile.madad.sound.SoundTap
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.LastLinesWorker
import com.echoledger.mobile.net.LiveUsage
import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.net.SttEvent
import com.echoledger.mobile.recording.Pcm
import java.io.IOException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import okhttp3.OkHttpClient

/** What a call needs of the server and of the captions of before. */
internal interface AppHost : CallHost {
    /** The server's id of this recording. Null until it has one. */
    fun session(): String?

    /** The same, and the server is asked for one when there is none. Null: it can't have one now. */
    suspend fun opensSession(): String?

    /** The server, for as long as the account is still the one this recording began with. */
    suspend fun api(): ApiClient?

    /** The keys of the relay, as the server's settings name them. */
    fun relayPins(): List<String>

    /** Streams as the captions of before have them. Null: there are none, and the person was told why. */
    suspend fun plainTicket(secondEngine: Boolean): SttTokenResponse?

    /** No engine had room for this call's streams, once at least. */
    fun noRoom(): Boolean = false

    /** The same after the engine [refusedBy] refused a stream as full. */
    suspend fun ticketAfterRefusal(refusedBy: String): SttTokenResponse? = plainTicket(false)

    /** What the captions of before show. */
    fun said(side: EarSide, event: SttEvent)

    /** What they say while nobody hears. Null: they are live. */
    fun shows(what: SttCapacity.Shown?)
}

/** The real parts of a call: the library's rules, the engine's streams and the connection to the relay. */
internal class AppCall(
    private val context: Context,
    private val host: AppHost,
    private val usage: LiveUsage,
    private val streams: () -> OkHttpClient,
    /** It outlives the recording service: the last answers come after the recording. */
    private val scope: CoroutineScope,
    /** Where the lines of a call wait for the server when it is over. */
    private val lastLines: LastLines,
    private val networks: Networks = PhoneNetworks(context),
    /** Whether the library with the rules is here. A test loads its own, by its place. */
    private val library: () -> Boolean = { Keeper.load() }
) : CallParts {
    /** It belongs to the call and not to one connection: a record that begins again after a fault gets a new one. */
    private val choice = Choice()

    override fun record(first: Recorded, recordedMs: () -> Long, relay: ToRelay, watcher: Watcher) =
        KeptCall.start(context, first, recordedMs, relay, watcher)

    override fun ear(heard: Heard): Ear = AppEar(heard)

    override fun way(call: String, tap: SoundTap, back: FromRelay): Way? = if (library()) AppWay(call, tap, back) else null

    override fun lines(contract: String, snapshot: List<String>) {
        lastLines.keep(host.recording, contract, snapshot)?.let { LastLinesWorker.enqueue(context, it) }
    }

    override fun forget() = lastLines.forget(host.recording)

    override fun spokenTo(file: String?, take: (String) -> Unit) {
        scope.launch {
            for (wait in ASK_AGAIN_MS + null) {
                try {
                    val api = host.api() ?: return@launch
                    return@launch take(SpokenTo.input(file, if (file == null) SpeakAnswer(api.account().spokenToAs) else api.speak(file)))
                } catch (e: IOException) {
                    // An older server, or no right to it: it stays not said.
                    if (e is ApiException && e.status in 400..499) return@launch
                }
                delay(wait ?: return@launch)
            }
        }
    }

    override fun card() = CardSender(AppCards(), ShareDoor(context), CallTexts.of(context), SystemClock::elapsedRealtime)

    /** The saved agreement of this recording, asked for as the person who made it. */
    private inner class AppCards : CardServer {
        override suspend fun saved(): SavedAgreement? = host.session()?.let { api().callAgreement(it) }

        override suspend fun page(agreement: String) = api().agreementPage(agreement)

        override suspend fun address(agreement: String, press: String) = api().agreementAddress(agreement, press)

        private suspend fun api() = host.api() ?: throw IOException("signed out")
    }

    /** [FirstEar] with both sides of the recording at 16 kHz. */
    private inner class AppEar(private val heard: Heard) : Ear {
        private val reports = ReportedUsage(usage, host::session)
        private val tickets = EarTickets(
            translated = { body ->
                val session = host.opensSession() ?: throw IOException("the server has no recording yet")
                (host.api() ?: throw IOException("signed out")).callEar(session, body)
            },
            plain = host::plainTicket,
            unused = reports::unused,
            scope = scope,
            steadyMs = SystemClock::elapsedRealtime,
            afterRefusal = host::ticketAfterRefusal
        )

        @Volatile
        private var muted = false

        private val ear = FirstEar(
            everybody = false,
            makeRules = { if (library()) LibraryEar(false) else null },
            door = object : EarDoor {
                override fun heard(line: Long, input: String) = heard.words(line, input)

                override fun app(input: String) = heard.says(input)
            },
            tickets = tickets,
            open = { grant, listener -> StreamerStream(grant, listener, streams()) },
            usage = reports,
            captions = object : EarCaptions {
                override fun event(side: EarSide, event: SttEvent) = host.said(side, event)

                override fun shown(what: SttCapacity.Shown?) {
                    heard.captions(
                        when (what) {
                            null, SttCapacity.Shown.Connecting -> "on"
                            SttCapacity.Shown.Starting, SttCapacity.Shown.Reconnecting, SttCapacity.Shown.NoRoom -> "reconnecting"
                            SttCapacity.Shown.Unavailable -> "off"
                        }
                    )
                    host.shows(what)
                }
            },
            recordedMs = host::recordedMs,
            scope = scope,
            noRoom = host::noRoom
        )

        override fun captions(on: Boolean) = if (on) {
            tickets.languages = languagesOf(host.now())
            ear.start()
        } else {
            ear.stop()
        }

        override fun language() {
            ear.stop()
            captions(true)
        }

        override fun put(stereo: ShortArray, recordedFrames: Long) {
            val startMs = (recordedFrames - stereo.size / 2).coerceAtLeast(0) * 1_000 / Pcm.CAPTURE_RATE
            val (me, them) = Pcm.deinterleave(stereo)
            // Silence keeps its stream open and its clock right.
            if (muted) me.fill(0)
            ear.sound(EarSide.ME, sixteen(me), startMs)
            ear.sound(EarSide.THEM, sixteen(them), startMs)
        }

        private fun sixteen(side: ShortArray) = Pcm.toLittleEndianBytes(Pcm.downsample48To16(side))

        // The recorder gives nothing meanwhile, and the ear's clock is the recording's: it stands still with it.
        override fun pause(on: Boolean) = Unit

        override fun mute(on: Boolean) {
            muted = on
        }

        override fun loudspeaker(on: Boolean) = ear.loudspeaker(on)

        override fun names(input: String) = ear.names(input)

        override fun isWith(file: String?) {
            tickets.project = file
        }

        override fun finish() = ear.close()

        override fun leave() = ear.forget()
    }

    /** One connection to the relay with its texts and its sound. */
    private inner class AppWay(call: String, tap: SoundTap, back: FromRelay) : Way {
        @Volatile
        private var left = false

        private val talk = RelayTalk(
            call,
            object : RelayTalk.ToRecord {
                override fun result(call: String, result: String) = back.result(result)

                override fun relayIs(call: String, now: String) = back.relayIs(now)

                override fun whole(call: String) = back.whole()
            }
        )
        private val sound = CallSound(tap)
        private val picked = Picked()
        private val relay = CallRelay(
            ServerTickets({ !left }, host::session, host::relayPins, picked, choice) { session, person, again ->
                val now = host.now()
                (host.api() ?: throw IOException("signed out")).callTicket(session, me = null, them = single(now.speaks), person, again)
            },
            talk,
            sound,
            networks
        ) { news ->
            // Both belong to the connection's thread, and this is its last word.
            if (news is RelayNews.Ended) {
                sound.close()
                talk.close()
            }
        }

        init {
            talk.wake = relay::wake
            relay.start()
        }

        override fun give(at: CallTime, leaves: Leaves): Boolean = talk.give(at, leaves)

        override fun whole(parts: List<KeptMessage>) = talk.whole(parts)

        override fun wake() = relay.wake()

        override fun hole(word: String) {
            CallSound.Hole.read(word)?.let(sound::hole)
        }

        override fun names(json: String) = talk.names(json)

        override fun knowsMore() = relay.wantsAnother()

        override fun isWith(file: String?) {
            if (picked.pick(file)) relay.wantsAnother()
        }

        override fun stop() = relay.stop()

        override fun leave() {
            left = true
            sound.stop()
            relay.leave()
        }
    }

    companion object {
        /** When the server could not be reached, how the two are spoken to is asked for again after so long. */
        private val ASK_AGAIN_MS = listOf(3_000L, 20_000L, 60_000L)

        /** The languages a side can be named in, in the relay's ticket. */
        private val SPOKEN = setOf("ar", "ur", "en")

        private fun single(speaks: String?): String? = speaks?.takeIf { it in SPOKEN }
    }
}
