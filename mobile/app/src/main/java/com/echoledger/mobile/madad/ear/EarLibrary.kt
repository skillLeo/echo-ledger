package com.echoledger.mobile.madad.ear

/**
 * The names of the library (services/madad-phone/src/ear.rs), and nothing else: use [EarRules]. An answer is UTF-8 text;
 * null when the phone has no memory for it. `side` is [EarSide.number].
 */
internal object EarLibrary {
    @JvmStatic
    external fun create(everybody: Boolean): Long

    @JvmStatic
    external fun names(handle: Long, steadyMs: Long, recMs: Long, input: ByteArray): ByteArray?

    @JvmStatic
    external fun loudspeaker(handle: Long, steadyMs: Long, recMs: Long, on: Boolean): ByteArray?

    @JvmStatic
    external fun level(handle: Long, steadyMs: Long, recMs: Long, side: Int, rms: Float): ByteArray?

    @JvmStatic
    external fun start(handle: Long, steadyMs: Long, recMs: Long): ByteArray?

    @JvmStatic
    external fun opened(handle: Long, steadyMs: Long, recMs: Long, side: Int, run: Long, protocol: ByteArray): ByteArray?

    @JvmStatic
    external fun heard(handle: Long, steadyMs: Long, recMs: Long, side: Int, run: Long, baseMs: Long, message: ByteArray): ByteArray?

    @JvmStatic
    external fun moved(handle: Long, steadyMs: Long, recMs: Long, side: Int, from: Long, to: Long): ByteArray?

    @JvmStatic
    external fun ended(handle: Long, steadyMs: Long, recMs: Long, side: Int, run: Long, lost: Boolean): ByteArray?

    @JvmStatic
    external fun tick(handle: Long, steadyMs: Long, recMs: Long): ByteArray?

    @JvmStatic
    external fun close(handle: Long)
}
