package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.NameAdded
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Test

/** What exactly "Add this name" sends to the server, and what its answers become (docs/MADAD_API.md, MX-44). */
class AddedNameSentTest : AppTest() {
    private var tickets = 0
    private val names by lazy {
        val api = ApiClient(server.baseUrl, emptyList(), "7|token")
        CallNames({ true }, { "01J0000000000000000000FILE" }, api::addName) { tickets++ }
    }

    private fun add(name: String, status: Int, answer: String): NameAdded = runBlocking {
        server.onAny(FakeServer.json(status, answer))
        names.add("01J0000000000000000000FILE", name)
    }

    @Test
    fun `the name goes to the words of this project, and comes back as the list has it`() {
        assertEquals(NameAdded.Known("Zentrix", true), add("zentrix \"Q\"", 201, """{"name":"Zentrix","in_call":true}"""))
        val sent = server.requests.single()
        assertEquals("POST /api/madad/projects/01J0000000000000000000FILE/names", "${sent.method} ${sent.url.encodedPath}")
        assertEquals("""{"name":"zentrix \"Q\""}""", sent.body?.utf8())
        assertEquals(1, tickets)
        // A server that says nothing of the call: nobody is told that the call knows it.
        assertEquals(NameAdded.Known("Zentrix", false), add("Zentrix", 201, """{"name":"Zentrix"}"""))
    }

    @Test
    fun `a refusal of the server becomes its own words`() {
        val refused = """{"message":"No.","code":"names_full"}"""
        assertEquals(NameAdded.Not("names.full"), add("Zentrix", 409, refused))
        assertEquals(NameAdded.Not("names.number"), add("Zentrix", 422, refused.replace("names_full", "name_is_number")))
        assertEquals("a page of somebody in between", NameAdded.Not("names.failed"), add("Zentrix", 201, "<html>"))
        assertEquals(0, tickets)
    }
}
