package com.echoledger.mobile.madad.ear

import com.echoledger.mobile.data.Grant
import com.echoledger.mobile.net.AssistTerms
import com.echoledger.mobile.net.SttStreamer
import okhttp3.OkHttpClient

/** A stream of today's captions ([SttStreamer]) for the ear, which also gets the engine's messages as they came. */
internal class StreamerStream(
    grant: Grant,
    listener: EarStream.Listener,
    client: OkHttpClient,
    /** The names the engine is told to listen for (AssemblyAI only). */
    terms: AssistTerms.Listener? = null
) : EarStream {
    private val streamer = SttStreamer(
        grant,
        onEvent = listener::event,
        client = client,
        terms = terms,
        onEnd = listener::ended,
        onRaw = listener::message
    )

    override fun start() = streamer.start()

    override fun send(pcm: ByteArray) {
        streamer.sendPcm(pcm)
    }

    override fun stop() = streamer.stop()

    override fun handOver(): ByteArray = streamer.handOver()

    override fun carry(pcm: ByteArray) = streamer.carry(pcm)

    override fun lostMs(): Long = streamer.letGoMs()

    override fun opened(): Boolean = streamer.opened()

    override fun streamedMs(): Long = streamer.streamedMs()
}
