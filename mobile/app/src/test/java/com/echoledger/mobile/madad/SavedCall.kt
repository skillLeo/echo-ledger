package com.echoledger.mobile.madad

import java.io.File

/** The saved story of the design as the screens see it at a moment (tools/madad-pretend-call/calls). */
internal object SavedCall {
    /** The story in which our user reads [language], and the other side speaks another one. */
    private val STORY = mapOf("ur" to "story-ar", "ar" to "story-en", "en" to "story-ur")

    fun messages(language: String): List<String> =
        File("../../tools/madad-pretend-call/calls/${STORY.getValue(language)}.jsonl").readLines().filter { it.contains("\"seq\"") }

    /** The call after every message up to [ms] on its own clock. */
    fun at(language: String, ms: Long): CallNow {
        val reader = CallReader(clock = { 0L }, later = { _, _ -> }, needs = { error("Nothing is missing in a saved call") })
        for (message in messages(language)) {
            if (CallJson.decodeFromString<CallMessage>(message).atMs > ms) break
            reader.take(message)
        }
        return reader.now()
    }

    /** The moments of the design's pictures, in milliseconds. */
    const val BEFORE = 3_000L
    const val TALK = 33_500L
    const val PRICE = 256_500L
    const val NOT_SURE = 297_500L
    const val DAY_OFF = 327_500L
    const val CLOCKS = 369_500L
    const val READ_BACK = 549_900L
    const val AGREED = 573_400L

    /** The shared words and values, from the files the app has packed. */
    fun words(language: String): CallLanguage = CallLanguage(language, TEXTS)

    private val TEXTS by lazy {
        fun read(name: String) = File("../../tokens/words/$name").readText()
        CallTexts(CallWords(read("call.json")), ValueText(read("values.json")), AskAgainTexts(read("ask_again.json")))
    }
}
