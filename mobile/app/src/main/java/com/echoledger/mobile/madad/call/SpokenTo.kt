package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.people.SpeakAnswer
import kotlinx.serialization.json.addJsonObject
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import kotlinx.serialization.json.putJsonArray
import kotlinx.serialization.json.putJsonObject

/** How the people of a call are spoken to, as its rules take it (services/madad-record/README.md). */
internal object SpokenTo {
    /** [file]: whose people [said] is about; null: it says something of our user alone. */
    fun input(file: String?, said: SpeakAnswer): String = buildJsonObject {
        put("in", "spoken_to")
        putJsonObject("data") {
            put("file_id", file)
            put("me", said.me)
            putJsonArray("people") {
                said.people.forEach { one ->
                    addJsonObject {
                        put("name", one.name)
                        put("spoken_to_as", one.form)
                    }
                }
            }
        }
    }.toString()
}
