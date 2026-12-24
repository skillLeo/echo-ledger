package com.echoledger.mobile.ui

import com.echoledger.mobile.data.ListIcon
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * Labels v2 on the phone (contract 2.0.0-ce, flag labels_v2): a list's icon is read, sent and taken off; Add suggested
 * labels takes the row the server gives back; Undo after Delete calls restore and reads the row again.
 */
class LabelsV2ModelTest : AppTest() {
    private lateinit var vm: MainViewModel

    private val urgent = """{"key":"urgent","name":"Urgent","color":"#e15f56","position":0,"count":2,"icon":"flame"}"""

    @Before
    fun setUp() {
        vm = MainViewModel(app).clearedAfterTest()
        runBlocking { app.pairLocally(server) }
    }

    private fun body(method: String, path: String) = Json.parseToJsonElement(server.requestsTo(method, path).last().bodyText()).jsonObject

    @Test
    fun aListsIconIsReadSentAndTakenOff() {
        server.on("GET", "/api/lists", FakeServer.json(200, """{"data":[$urgent]}"""))
        runBlocking { vm.loadLists() }
        assertEquals("flame", vm.lists.value.single().icon)

        val calls = """{"data":{"key":"calls","name":"Calls","color":"#1d93b8","position":1,"icon":"phone"}}"""
        server.on("POST", "/api/lists", FakeServer.json(201, calls))
        assertTrue(runBlocking { vm.createList("Calls", "#1d93b8", "phone") }.isSuccess)
        assertEquals(JsonPrimitive("phone"), body("POST", "/api/lists")["icon"])

        server.on("PATCH", "/api/lists/urgent", FakeServer.json(200, """{"data":{"key":"urgent","name":"Urgent","color":"#e15f56"}}"""))
        assertTrue(runBlocking { vm.updateList("urgent", icon = ListIcon(null)) }.isSuccess)
        // Off: the key is sent as null, so the server takes it off.
        assertEquals(JsonNull, body("PATCH", "/api/lists/urgent")["icon"])
        assertTrue(runBlocking { vm.updateList("urgent", color = "#9159d6") }.isSuccess)
        // Not named: the icon stays as it is.
        assertFalse(body("PATCH", "/api/lists/urgent").containsKey("icon"))
    }

    @Test
    fun addSuggestedLabelsTakesTheRowTheServerGivesBack() {
        server.on(
            "POST",
            "/api/lists/defaults",
            FakeServer.json(
                200,
                """{"data":[$urgent,{"key":"done","name":"Done","color":"#2d9a63","position":1,"icon":"circle-check"}],"added":["done"]}"""
            )
        )
        assertEquals(listOf("done"), runBlocking { vm.addDefaultLabels() })
        assertEquals(listOf("Urgent", "Done"), vm.lists.value.map { it.name })
    }

    @Test
    fun undoAfterDeleteRestoresAndReadsTheRowAgain() {
        server.on("GET", "/api/lists", FakeServer.json(200, """{"data":[$urgent]}"""))
        runBlocking { vm.loadLists() }
        val deleted = """{"key":"urgent","changed":2,"restore_until":"2026-12-25T10:01:00Z"}"""
        server.on("DELETE", "/api/lists/urgent", FakeServer.json(200, deleted))
        assertTrue(runBlocking { vm.deleteList("urgent") })
        assertTrue(vm.lists.value.isEmpty())
        server.on("POST", "/api/lists/urgent/restore", FakeServer.json(200, """{"data":$urgent,"changed":2}"""))
        assertTrue(runBlocking { vm.restoreList("urgent") })
        assertEquals(1, server.requestsTo("POST", "/api/lists/urgent/restore").size)
        assertEquals(listOf("Urgent"), vm.lists.value.map { it.name })
    }

    @Test
    fun anUndoTooLateSaysSo() {
        server.on(
            "POST",
            "/api/lists/urgent/restore",
            FakeServer.json(410, """{"message":"It's too late to undo.","code":"restore_expired"}""")
        )
        server.on("GET", "/api/lists", FakeServer.json(200, """{"data":[]}"""))
        assertFalse(runBlocking { vm.restoreList("urgent") })
        assertEquals("It's too late to undo.", vm.message.value)
    }
}
