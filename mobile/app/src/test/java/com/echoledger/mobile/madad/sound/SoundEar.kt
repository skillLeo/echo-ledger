package com.echoledger.mobile.madad.sound

/** The relay's ear (services/madad-phone/src/heard.rs), only in a library made for tests: what arrived, cut out as it does. */
internal object SoundEar {
    @JvmStatic
    external fun create(): Long

    /** The side of [message], 0 or 1; -1 when it is no message of the contract, -2 when this sound is there already. */
    @JvmStatic
    external fun hears(ear: Long, message: ByteArray): Int

    /** What arrived of [side] between two places of the recording, 16 kHz; null when a piece of it is missing. */
    @JvmStatic
    external fun heard(ear: Long, side: Int, fromMs: Long, toMs: Long): ShortArray?

    @JvmStatic
    external fun close(ear: Long)
}
