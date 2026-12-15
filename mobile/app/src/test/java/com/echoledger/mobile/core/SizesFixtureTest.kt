package com.echoledger.mobile.core

import java.io.File
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.long
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Every size the phone shows (a recording's file, a voice note, a project's file, an import, a receipt, an update, the
 * storage figures), against the cases the server, the console and the desktop check too (web/tests/Fixtures/sizes.json):
 * one 1024-based rule, MB under 1 GB, else GB, in [StorageRules.size].
 */
class SizesFixtureTest {
    private fun fixtureFile(): File {
        var dir: File? = File(System.getProperty("user.dir")).absoluteFile
        while (dir != null) {
            val f = File(dir, "web/tests/Fixtures/sizes.json")
            if (f.isFile) return f
            dir = dir.parentFile
        }
        error("web/tests/Fixtures/sizes.json not found above ${System.getProperty("user.dir")}")
    }

    @Test
    fun everySizeFollowsTheRuleEveryAppShares() {
        val cases = Json.parseToJsonElement(fixtureFile().readText()).jsonObject.getValue("cases").jsonArray
        assertTrue(cases.isNotEmpty())
        for (case in cases) {
            val bytes = case.jsonObject.getValue("bytes").jsonPrimitive.long
            assertEquals("$bytes bytes", case.jsonObject.getValue("text").jsonPrimitive.content, StorageRules.size(bytes))
        }
    }
}
