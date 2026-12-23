package com.echoledger.mobile.data

import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** `retention` (contract 2.0.0-am, STO-A) as the phone reads it, its absence on an older server, and the fields around it. */
class RetentionModelTest {
    @Test
    fun readsTheChoiceTheDaysInUseTheRangeAndEveryOption() {
        val account = ApiJson.decodeFromString(
            AccountDto.serializer(),
            """
            {"name": "Ayesha", "email": "a@example.test",
             "retention": {"days": null, "scope": "audio", "effective_days": 30, "default_days": 30, "max_days": 365,
               "never_allowed": false, "custom": {"min": 1, "max": 365}, "trash_days": 7, "trash_hours": 168,
               "options": [{"days": 7, "available": true, "lowest_plan": null},
                           {"days": 90, "available": false, "lowest_plan": "pro", "something_new": 1},
                           {"days": 0, "available": false, "lowest_plan": "business"}],
               "something_else": true}}
            """.trimIndent()
        )
        val r = account.retention!!
        assertNull(r.days)
        assertEquals("audio", r.scope)
        assertEquals(30, r.effectiveDays)
        assertEquals(30, r.defaultDays)
        assertEquals(365, r.maxDays)
        assertFalse(r.neverAllowed)
        assertEquals(1..365, r.custom!!.min..r.custom!!.max)
        assertEquals(7, r.trashDays)
        assertEquals(168, r.trashHours)
        assertEquals(listOf(7, 90, 0), r.options.map { it.days })
        assertEquals("business", r.options.last().lowestPlan)
        assertFalse(r.options[1].available)
    }

    @Test
    fun neverDeletedReadsAsNoDays() {
        val r = ApiJson.decodeFromString(
            RetentionDto.serializer(),
            """{"days": 0, "scope": "all", "effective_days": null, "default_days": null, "max_days": null, "never_allowed": true}"""
        )
        assertEquals(0, r.days)
        assertEquals("all", r.scope)
        assertNull(r.effectiveDays)
        assertNull(r.maxDays)
        assertTrue(r.neverAllowed)
    }

    @Test
    fun anOlderServerSendsNothingAndEverythingStillReads() {
        val older = """{"name": "Ayesha", "email": "a@example.test", "language": "en"}"""
        assertNull(ApiJson.decodeFromString(AccountDto.serializer(), older).retention)
        assertNull(ApiJson.decodeFromString(AccountDto.serializer(), """{"retention": null}""").retention)
        assertFalse(ApiJson.decodeFromString(ClientDto.serializer(), """{"id": "c1", "name": "Acme"}""").keepForever)
        assertFalse(ApiJson.decodeFromString(BinItemDto.serializer(), """{"id": "s1"}""").audioOnly)
    }

    @Test
    fun readsThePreviewTheProjectsKeepForeverAndAnAudioOnlyTrashRow() {
        val p = ApiJson.decodeFromString(
            RetentionPreviewDto.serializer(),
            """{"days": 7, "scope": "audio", "recordings": 42, "bytes": 3328599654, "trash_days": 7}"""
        )
        assertEquals(42, p.recordings)
        assertEquals(3_328_599_654L, p.bytes)
        assertTrue(ApiJson.decodeFromString(ClientDto.serializer(), """{"id": "c1", "name": "Acme", "keep_forever": true}""").keepForever)
        assertTrue(ApiJson.decodeFromString(BinItemDto.serializer(), """{"id": "s1", "audio_only": true}""").audioOnly)
    }

    /** The server's own answer with some choices locked (docs/api-samples): every option's lock and plan as it sent them. */
    @Test
    fun readsTheServersLockedChoices() {
        val r = ApiJson.decodeFromString(
            RetentionDto.serializer(),
            File("../../docs/api-samples/settings_retention_locked.json").readText()
        )
        assertEquals(
            listOf(
                Triple(7, true, null),
                Triple(14, true, null),
                Triple(30, true, null),
                Triple(60, false, "pro"),
                Triple(90, false, "pro"),
                Triple(0, false, "business")
            ),
            r.options.map { Triple(it.days, it.available, it.lowestPlan) }
        )
        assertEquals(14, r.days)
        assertEquals(14, r.effectiveDays)
        assertEquals(30, r.maxDays)
        assertEquals(1..30, r.custom!!.min..r.custom!!.max)
    }
}
