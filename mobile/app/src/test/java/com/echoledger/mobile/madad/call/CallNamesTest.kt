package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.NameAdded
import com.echoledger.mobile.net.ApiException
import java.io.IOException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.runTest
import kotlinx.coroutines.yield
import org.junit.Assert.assertEquals
import org.junit.Test

/** Whose list a name goes to, and what the relay hears of it. The same rules as desktop/src-tauri/src/madad/names.rs. */
class CallNamesTest {
    private var runs = true
    private var with: String? = "p_1"
    private var answer: suspend (String) -> AddedName = { AddedName(it, true) }
    private val sent = mutableListOf<Pair<String, String>>()
    private var tickets = 0
    private val names = CallNames(
        { runs },
        { with },
        { file, name ->
            sent += file to name
            answer(name)
        },
        { tickets++ }
    )

    @Test
    fun `it goes to the person the call is with, and then the relay reads the file again`() = runTest {
        answer = { AddedName("Zentrix", true) }
        assertEquals(NameAdded.Known("Zentrix", true), names.add("p_1", "zentrix"))
        assertEquals(listOf("p_1" to "zentrix"), sent)
        assertEquals(1, tickets)
    }

    @Test
    fun `nothing leaves the phone when somebody else was picked meanwhile or the call is over`() = runTest {
        with = "p_2"
        assertEquals(NameAdded.Not("names.person"), names.add("p_1", "Zentrix"))
        with = null
        assertEquals(NameAdded.Not("names.person"), names.add("p_1", "Zentrix"))
        with = "p_1"
        runs = false
        assertEquals(NameAdded.Not("names.over"), names.add("p_1", "Zentrix"))
        assertEquals(emptyList<Any>(), sent)
        assertEquals(0, tickets)
    }

    @Test
    fun `a name that has gone out is finished, also when the field is closed meanwhile`() = runTest {
        val server = CompletableDeferred<AddedName>()
        answer = { server.await() }
        val field = launch { names.add("p_1", "Zentrix") }
        yield()
        field.cancel()
        server.complete(AddedName("Zentrix", true))
        field.join()
        assertEquals(listOf("p_1" to "Zentrix"), sent)
        assertEquals("the relay reads the file again", 1, tickets)
    }

    @Test
    fun `a refusal says why, and the relay is not asked for anything`() = runTest {
        val whys = mapOf(
            ApiException(422, "", "name_is_number") to "names.number",
            ApiException(422, "", "validation_failed") to "names.short",
            ApiException(409, "", "names_full") to "names.full",
            ApiException(404, "", "not_found") to "names.failed",
            IOException("no internet") to "names.failed"
        )
        for ((fault, why) in whys) {
            answer = { throw fault }
            assertEquals(NameAdded.Not(why), names.add("p_1", "Zentrix"))
        }
        assertEquals(0, tickets)
    }
}
