package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.NameAdded
import com.echoledger.mobile.net.ApiException
import java.io.IOException
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.withContext
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/**
 * The answer of `POST /api/madad/projects/{project}/names` (docs/MADAD_API.md, MX-44): the name as the list has it, and whether a
 * call that runs reads that list.
 */
@Serializable
data class AddedName(val name: String, @SerialName("in_call") val inCall: Boolean = false)

/**
 * "Add this name" for one recording. The name goes to the list of the person the call is with at this moment, and to nobody
 * else's. Then the call asks for a new ticket, so the relay reads the file again and the name is known from the next line on.
 * Nothing here waits for the recording or holds it, and no name is ever written into a log.
 */
internal class CallNames(
    private val runs: () -> Boolean,
    /** The file the call is with now; null: nobody's. */
    private val with: () -> String?,
    private val send: suspend (file: String, name: String) -> AddedName,
    private val knowsMore: () -> Unit
) {
    suspend fun add(file: String, name: String): NameAdded = when {
        !runs() -> NameAdded.Not("names.over")

        with() != file -> NameAdded.Not("names.person")

        // What has gone out is finished, also when the field is closed meanwhile: the server may have the name already.
        else -> withContext(NonCancellable) {
            try {
                send(file, name).let { NameAdded.Known(it.name, it.inCall) }.also { knowsMore() }
            } catch (e: IOException) {
                NameAdded.Not(WHY[(e as? ApiException)?.code] ?: "names.failed")
            }
        }
    }

    private companion object {
        val WHY = mapOf("name_is_number" to "names.number", "validation_failed" to "names.short", "names_full" to "names.full")
    }
}
