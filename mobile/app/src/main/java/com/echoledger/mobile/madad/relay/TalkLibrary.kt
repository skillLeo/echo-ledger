package com.echoledger.mobile.madad.relay

/**
 * The names of the library's door for the text beside the sound (services/madad-phone/src/way.rs), and nothing else: use
 * [RelayTalk]. Text crosses as UTF-8. A handle is used by one thread at a time.
 */
internal object TalkLibrary {
    @JvmStatic
    external fun create(call: ByteArray, steadyMs: Long): Long

    /** A message of the record. False: the relay is away. */
    @JvmStatic
    external fun message(handle: Long, steadyMs: Long, recMs: Long, seq: Long, type: ByteArray, json: ByteArray): Boolean

    @JvmStatic
    external fun job(handle: Long, steadyMs: Long, recMs: Long, json: ByteArray): Boolean

    @JvmStatic
    external fun names(handle: Long, steadyMs: Long, names: ByteArray)

    /** The whole call as it is now, for the web pages that follow it: one message of the record in each line. */
    @JvmStatic
    external fun whole(handle: Long, parts: ByteArray)

    /** 0: it goes, 1: it waits, 2: nobody may have it. */
    @JvmStatic
    external fun sound(handle: Long): Int

    /** 0: nothing, 1: a text, 2: a text, after the sound from before it, 3: another part of the whole call, after everything else. */
    @JvmStatic
    external fun next(handle: Long, steadyMs: Long): Int

    @JvmStatic
    external fun take(handle: Long): ByteArray?

    /** What the record has to be told, one in each line, as [heard] and [lost] have it: `is on`, `is away`, `is new`, `r` and a result, `whole`. */
    @JvmStatic
    external fun ready(handle: Long, steadyMs: Long, message: ByteArray): ByteArray?

    @JvmStatic
    external fun heard(handle: Long, message: ByteArray): ByteArray?

    @JvmStatic
    external fun lost(handle: Long): ByteArray?

    @JvmStatic
    external fun ticket(handle: Long, steadyMs: Long, token: ByteArray)

    /** Numbers for the log, never a word. */
    @JvmStatic
    external fun counts(handle: Long): ByteArray?

    /** Where the rules broke since the last question, the place in the code alone; null when they did not. */
    @JvmStatic
    external fun fault(handle: Long): ByteArray?

    @JvmStatic
    external fun close(handle: Long)
}
