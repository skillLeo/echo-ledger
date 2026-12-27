package com.echoledger.mobile.madad.keeper

/**
 * The names of the library (services/madad-phone/src/java.rs), and nothing else: use [Keeper]. The rules of a call are in
 * it, the same ones the computer and the relay have. An answer is UTF-8 text; null when the phone has no memory for it.
 */
internal object KeeperLibrary {
    @JvmStatic
    external fun create(): Long

    @JvmStatic
    external fun open(handle: Long, call: ByteArray, steadyMs: Long, recMs: Long, state: ByteArray, hearAllOfMe: Boolean): ByteArray?

    @JvmStatic
    external fun app(handle: Long, steadyMs: Long, recMs: Long, input: ByteArray): ByteArray?

    @JvmStatic
    external fun relay(handle: Long, steadyMs: Long, recMs: Long, result: ByteArray): ByteArray?

    @JvmStatic
    external fun tick(handle: Long, steadyMs: Long, recMs: Long): ByteArray?

    /** Below 0: none. */
    @JvmStatic
    external fun catchUp(handle: Long, from: Long, lines: Long): ByteArray?

    @JvmStatic
    external fun counts(handle: Long): ByteArray?

    @JvmStatic
    external fun close(handle: Long)

    /** Only in a library made for tests: breaks the rules on purpose, or [ends] the app. */
    @JvmStatic
    external fun breakDown(handle: Long, text: ByteArray, ends: Boolean): ByteArray?
}
