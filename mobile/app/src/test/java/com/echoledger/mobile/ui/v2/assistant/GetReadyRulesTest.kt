package com.echoledger.mobile.ui.v2.assistant

import android.content.Context
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.PrepContext
import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.util.FixedClockRule
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** Get ready's answers as the phone reads them, its rules in words, and the prep as the relay reads it (V23-24). */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class GetReadyRulesTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    @get:Rule
    val clock = FixedClockRule()

    @Test
    fun `a prep says when it last changed and whether the server reads spoken words`() {
        val p = Prep.of(
            kotlinx.serialization.json.Json.parseToJsonElement(
                """{"id":"p1","updated_at":"2026-12-20T09:30:00Z","limits":{"voice_words":true,"voice_notes":10}}"""
            )
        )!!
        assertEquals("2026-12-20T09:30:00Z", p.updatedAt)
        assertEquals(true, p.limits?.voiceWords)
        assertTrue(PrepRules.quickVoiceOn(p.limits))
        val older = Prep.of(kotlinx.serialization.json.Json.parseToJsonElement("""{"id":"p2","limits":{"voice_notes":10}}"""))!!
        assertNull("an older server: no", older.limits?.voiceWords)
        assertFalse(PrepRules.quickVoiceOn(older.limits))
        assertFalse(PrepRules.quickVoiceOn(null))
    }

    @Test
    fun `Coming up keeps the server's order, and an untitled draft says its first file, else when it was saved`() {
        val list = listOf(
            Prep("a", status = "armed", title = "Acme"),
            Prep("s", status = "scheduled", scheduledAt = "2026-12-23T10:00:00Z"),
            Prep("d", status = "draft", goals = "Ship it"),
            Prep("e", status = "draft"),
            Prep("o", status = "scheduled", scheduledAt = "2026-12-01T10:00:00Z")
        )
        assertEquals("the server's order, an empty draft left out", listOf("a", "s", "d", "o"), PrepRules.comingUp(list).map { it.id })

        val whenOf = { iso: String -> "at $iso" }
        val saved = { iso: String -> "Saved $iso" }
        val titled = Prep("t", title = "Acme weekly", counterpart = "Sara", scheduledAt = "T1")
        assertEquals(listOf("at T1", "Client", "Sara"), PrepRules.comingUpMeta(titled, "Client", whenOf, saved))
        // Untitled: its kind is its title already.
        assertEquals(listOf("at T1", "Sara"), PrepRules.comingUpMeta(titled.copy(title = ""), "Client", whenOf, saved))
        val file = PrepItem("i1", "job", "file", name = " Job ad.pdf ")
        val draft = Prep("u", items = listOf(PrepItem("i0", "job", "text"), file), updatedAt = "D1")
        assertEquals(listOf("Job ad.pdf"), PrepRules.comingUpMeta(draft, "Job interview", whenOf, saved))
        assertEquals(listOf("Saved D1"), PrepRules.comingUpMeta(draft.copy(items = emptyList()), "Job interview", whenOf, saved))
        assertEquals(emptyList<String>(), PrepRules.comingUpMeta(Prep("x"), "Job interview", whenOf, saved))
        assertEquals(
            "the person's words as the row shows them",
            listOf("<Job ad.pdf>"),
            PrepRules.comingUpMeta(draft, "Job interview", whenOf, saved) {
                "<$it>"
            }
        )
    }

    @Test
    fun `a saved day reads in the screen's language with Latin digits`() {
        val utc = java.time.ZoneOffset.UTC
        assertEquals("20 Dec", AssistantWords.dayOf("2026-12-20T09:30:00Z", java.util.Locale.ENGLISH, utc))
        val ur = AssistantWords.dayOf("2026-12-20T09:30:00Z", java.util.Locale("ur"), utc)!!
        assertTrue(ur, ur.startsWith("20 "))
        assertNull(AssistantWords.dayOf("not a time", java.util.Locale.ENGLISH, utc))
    }

    @Test
    fun `a day of another year has its year, saved or still to come`() {
        val utc = java.time.ZoneOffset.UTC
        val en = java.util.Locale.ENGLISH
        val ur = java.util.Locale("ur")
        assertEquals("2 Jan 2027, 09:30", AssistantWords.whenOf("2027-01-02T09:30:00Z", en, is24 = true, zone = utc))
        com.echoledger.mobile.util.AppClock.fix(java.time.Instant.parse("2027-01-02T12:00:00Z"), utc)
        assertEquals("2 Jan, 09:30", AssistantWords.whenOf("2027-01-02T09:30:00Z", en, is24 = true, zone = utc))
        assertEquals("20 Dec 2026", AssistantWords.dayOf("2026-12-20T09:30:00Z", en, utc))
        assertEquals("20 دسمبر 2026", AssistantWords.dayOf("2026-12-20T09:30:00Z", ur, utc))
        assertEquals("20 Dec 2026, 09:30", AssistantWords.whenOf("2026-12-20T09:30:00Z", en, is24 = true, zone = utc))
    }

    private val res = ApplicationProvider.getApplicationContext<Context>().resources

    private fun json(text: String) = Json.parseToJsonElement(text)

    private val prepJson = """{"data":{"id":"p1","meeting_type":"interview","title":"Acme","my_name":"Ayesha","use_project":true,
        "items":[{"id":"i1","section":"cv","kind":"file","name":"cv.pdf","mime":"application/pdf","pages":2,"status":"ready","position":0,"text":"…"},
                 {"id":"i2","section":"job","kind":"voice","duration_ms":42000,"status":"ready","edited":true,"position":1,"text":"I want the design lead role"},
                 {"id":"i3","section":"job","kind":"file","name":"scan.jpg","mime":"image/jpeg","status":"reading","position":2}],
        "prep":{"status":"ready","tier":"standard","corrections_left":4,"notice":"prep_light_to_save","pack":"## Your preparation",
          "result":{"summary":"آپ تیار ہیں","summary_en":"You are ready","gaps":["Figma"],
            "questions":[{"q":"Why Acme?","answer":"Because ⟦growth⟧.","type":"role","own":true},{"q":"","answer":"x"}],
            "missing_info":[{"key":"notice","question":"What is your notice period?"}]}},
        "limits":{"files":10,"pages":30.0,"voice_notes":10,"voice_seconds":180,"tiers":["light","standard"],"default_tier":"standard"},
        "documents":[{"file_id":"f1","name":"Brief","tokens":12,"text":"The brief"}]}}"""

    @Test
    fun `a prep is read whole, under data or not, and its log line has no words`() {
        val p = Prep.of(json(prepJson))!!
        assertEquals("p1", p.id)
        assertEquals("Ayesha", p.myName)
        assertEquals(3, p.items.size)
        assertEquals(42_000L, p.items[1].durationMs)
        assertEquals(30L, p.limits?.pages)
        assertEquals(listOf("light", "standard"), p.limits?.tiers)
        assertEquals(4L, p.build?.correctionsLeft)
        assertEquals("Why Acme?", p.build?.result?.questions?.first()?.q)
        assertTrue(p.build!!.result!!.questions.first().own)
        assertEquals(listOf("Figma"), p.build.result!!.gaps)
        assertEquals("notice", p.build.result!!.missingInfo.single().key)
        assertFalse(p.toString().contains("Ayesha"))
        assertFalse(p.items[1].toString().contains("design"))
        assertNull(Prep.of(json("""{"title":"no id"}""")))
        assertEquals(listOf("a", "b"), Prep.listFrom(json("""{"data":[{"id":"a"},{"id":"b"},{"title":"x"}]}""")).map { it.id })
    }

    @Test
    fun `the plan's Get ready limits and tiers come from the entitlements`() {
        val plan = AssistantPlan.of(
            json(
                """{"plan":{"key":"free"},"limits":{"prep":{"files":3,"voice_notes":2,"voice_seconds":60}},
                   "call_assistant":{"tiers":["light"],"features":["screen_help"]}}"""
            )
        )
        assertEquals("free", plan.planKey)
        assertEquals(3L, plan.prepLimits?.files)
        assertEquals(listOf("light"), plan.tiers)
        assertEquals(AssistantPlan(), AssistantPlan.of(json("""{"plan":{"key":"pro"}}""")).copy(planKey = null))
    }

    @Test
    fun `the plan's Call Assistant minutes on calls, none, some left, used up, or no limit`() {
        fun live(body: String) = AssistantPlan.of(json("""{"limits":{"assist_seconds":$body}}"""))
        val none = live("""{"limit":0,"used":0}""")
        assertEquals(false, none.liveInPlan)
        assertFalse(none.liveLeft)
        val some = live("""{"limit":900,"used":180}""")
        assertEquals(true, some.liveInPlan)
        assertEquals(720L, some.liveSecondsLeft)
        assertTrue(some.liveLeft)
        val used = live("""{"limit":900,"used":900}""")
        assertEquals(0L, used.liveSecondsLeft)
        assertFalse("used up: still in the plan, none left", used.liveLeft)
        val unlimited = live("""{"limit":null,"used":4000}""")
        assertEquals(true, unlimited.liveInPlan)
        assertNull(unlimited.liveSecondsLeft)
        assertTrue(unlimited.liveLeft)
        val unsaid = AssistantPlan.of(json("""{"limits":{}}"""))
        assertNull("an older server: not said", unsaid.liveInPlan)
        assertFalse(unsaid.liveLeft)
    }

    @Test
    fun `the boxes, and each kind's meeting type`() {
        assertEquals(listOf("job", "cv"), PrepRules.boxesOf(CallKind.Interview).map { it.section })
        assertEquals(listOf("client_asked", "my_work"), PrepRules.boxesOf(CallKind.Client).map { it.section })
        assertEquals(listOf("notes"), PrepRules.boxesOf(CallKind.General).map { it.section })
        assertEquals("boss", PrepRules.meetingTypeOf(CallKind.Client, Who.Team))
        assertEquals("existing_client", PrepRules.meetingTypeOf(CallKind.Client, Who.Client))
        assertEquals("interview", PrepRules.meetingTypeOf(CallKind.Practice))
        val draft = PrepRules.draftOf(CallKind.NewClient, mode = "fast")
        assertEquals("new_client", draft["meeting_type"]!!.jsonPrimitive.content)
        assertEquals("natural", draft["hint_level"]!!.jsonPrimitive.content)
        assertEquals("fast", draft["mode"]!!.jsonPrimitive.content)
    }

    @Test
    fun `limits are said with the server's numbers, and none is the app's own`() {
        val p = Prep.of(json(prepJson))!!
        val line = PrepRules.limitsLine(res, p.items, p.limits)!!
        assertTrue(line, line.contains("2") && line.contains("10"))
        assertNull(PrepRules.limitsLine(res, p.items, null))
        assertNull(PrepRules.filesFull(res, p.items, "job", p.limits, null))
        assertEquals(res.getString(R.string.ca_limit_files_per_box, 1), PrepRules.filesFull(res, p.items, "job", p.limits, perBox = 1))
        assertEquals(res.getString(R.string.ca_limit_files, 2), PrepRules.filesFull(res, p.items, "cv", PrepLimits(files = 2), null))
        assertEquals(res.getString(R.string.ca_limit_files_full), PrepRules.limitWords(res, "files", null))
        assertEquals(res.getString(R.string.ca_limit_reached), PrepRules.limitWords(res, "something_new", 3))
    }

    @Test
    fun `refusals in the app's words`() {
        fun words(status: Int, body: String) =
            PrepRules.refusalWords(res, FakeGetReady.refusal(status, body), PrepLimits(voiceSeconds = 180)) { "fallback" }
        assertEquals(res.getString(R.string.ca_err_voice_too_long, "3:00"), words(422, """{"code":"voice_too_long"}"""))
        assertEquals(
            res.getString(R.string.ca_err_tier_plan, res.getString(R.string.ca_tier_best), "Business"),
            PrepRules.refusalWords(
                res,
                FakeGetReady.refusal(
                    403,
                    """{"code":"feature_not_in_plan","feature":"prep_best","lowest_plan":"business"}"""
                ),
                null,
                {
                    "Business"
                }
            ) { "x" }
        )
        assertEquals(res.getString(R.string.ca_err_corrections_used), words(429, """{"code":"corrections_used"}"""))
        assertEquals(res.getString(R.string.ca_err_too_many), words(429, """{"code":"rate_limited"}"""))
        assertEquals("Voice notes are not set up on the server yet.", words(503, """{"code":"voice_not_set_up"}"""))
        assertEquals(res.getString(R.string.ca_err_not_set_up), words(503, """{"code":"prep_not_set_up"}"""))
        assertEquals("fallback", words(500, """{"code":"server_error"}"""))
        assertEquals("fallback", PrepRules.refusalWords(res, java.io.IOException("offline")) { "fallback" })
    }

    @Test
    fun `bubbles say what they are`() {
        val p = Prep.of(json(prepJson))!!
        val (cv, cvMeta) = PrepRules.bubbleLines(res, p.items[0])
        assertEquals("cv.pdf", cv)
        assertEquals(res.getQuantityString(R.plurals.ca_pages, 2, 2), cvMeta)
        val (voice, voiceMeta) = PrepRules.bubbleLines(res, p.items[1])
        assertEquals("I want the design lead role", voice)
        assertEquals("0:42 · " + res.getString(R.string.ca_edited), voiceMeta)
        assertEquals(PrepRules.Look.Photo, PrepRules.lookOf(p.items[2]))
        assertEquals(res.getString(R.string.ca_reading), PrepRules.bubbleLines(res, p.items[2]).second)
        assertTrue(PrepRules.needsPolling(p))
        assertEquals(listOf("i2", "i3"), PrepRules.itemsOf(p.items, "job").map { it.id })
    }

    @Test
    fun `Get ready's state, its progress, its tiers and its summary`() {
        val p = Prep.of(json(prepJson))!!
        assertEquals(ReadyState.Ready, PrepRules.readyState(p))
        assertEquals(ReadyState.None, PrepRules.readyState(p.copy(build = null)))
        assertEquals(res.getString(R.string.ca_progress_files, 1, 2), PrepRules.progressLine(res, p, CallKind.Interview, 0))
        val read = p.copy(items = p.items.map { it.copy(status = "ready") })
        assertEquals(res.getString(R.string.ca_progress_job), PrepRules.progressLine(res, read, CallKind.Interview, 1_000))
        assertEquals(res.getString(R.string.ca_progress_meeting), PrepRules.progressLine(res, read, CallKind.Client, 1_000))
        assertEquals(res.getString(R.string.ca_progress_writing), PrepRules.progressLine(res, read, CallKind.Client, 7_000))
        val tiers = PrepRules.planTiers(p.limits, null)!!
        assertEquals(listOf(Tier.Light, Tier.Standard), tiers)
        assertEquals(Tier.Light, PrepRules.firstTier(tiers, "light", p.limits))
        assertEquals("a tier the plan lost is not kept", Tier.Standard, PrepRules.firstTier(tiers, "best", p.limits))
        assertNull(PrepRules.planTiers(null, null))
        val result = p.build!!.result!!
        assertEquals("You are ready" to "آپ تیار ہیں", PrepRules.summaries(result, urduScreen = false))
        assertEquals("آپ تیار ہیں" to "You are ready", PrepRules.summaries(result, urduScreen = true))
    }

    @Test
    fun `the prep as the relay reads it, its preparation within the relay's limits`() {
        val p = Prep.of(json(prepJson))!!
        val context = PrepContext.of(p, "deadline: Friday")
        assertEquals(MeetingType.Interview, context.meetingType)
        val brief = context.first["brief"]!!.jsonObject
        assertEquals("Ayesha", brief["me_name"]!!.jsonPrimitive.content)
        val documents = context.first["documents"]!!.jsonArray
        assertEquals(listOf("prep", "f1"), documents.map { (it as JsonObject)["id"]!!.jsonPrimitive.content })
        assertEquals("deadline: Friday", context.first["memory"]!!.jsonPrimitive.content)
        val prepared = context.prepared!!["prep"]!!.jsonObject
        assertEquals("## Your preparation", prepared["pack"]!!.jsonPrimitive.content)
        assertEquals("an empty question is left out", 1, (prepared["questions"] as JsonArray).size)
        assertNull("no preparation before Get ready", PrepContext.of(p.copy(build = null)).prepared)
        val long = PrepDocument("f2", "Long", null, "x".repeat(PrepContext.MAX_DOCUMENT_TOKENS.toInt() * 4 + 8))
        assertTrue("over the budget: left out", PrepContext.documents(listOf(long)).isEmpty())
        assertEquals("a b", PrepContext.cut("a b c", 3))
    }

    @Test
    fun `a project's brief and memory become the relay's memory`() {
        val memory = PrepContext.memory(
            json(
                """{"data":{"brief":{"sections":{"goal":"Launch in March","people":["Sara","Ali"]}},
                   "memory":[{"kind":"decision","text":"Price is 4,200","happened_on":"2026-12-01"},{"kind":"note","text":" "}]}}"""
            )
        )!!
        assertEquals("goal: Launch in March\npeople: Sara; Ali\ndecision (2026-12-01): Price is 4,200", memory)
        assertNull(PrepContext.memory(json("""{"data":{}}""")))
    }

    @Test
    fun `a server time is read with +00 00, Z or no zone (UTC), on every Android this app runs on`() {
        val at = java.time.Instant.parse("2026-12-22T10:00:00Z").toEpochMilli()
        assertEquals(at, PrepRules.epochOf("2026-12-22T10:00:00+00:00"))
        assertEquals(at, PrepRules.epochOf("2026-12-22T10:00:00Z"))
        assertEquals(at, PrepRules.epochOf("2026-12-22T15:00:00+05:00"))
        assertEquals(at, PrepRules.epochOf("2026-12-22T10:00:00"))
        assertEquals(at, PrepRules.epochOf("2026-12-22 10:00:00"))
        assertNull(PrepRules.epochOf("tomorrow"))
        assertNull(PrepRules.epochOf(null))
        // The armed_until of an arm answer is read the same way.
        assertEquals(at, Prep.of(json("""{"id":"p1","armed_until":"2026-12-22T10:00:00+00:00"}"""))!!.armedUntil.let(PrepRules::epochOf))
    }

    @Test
    fun `a scheduled time is shown in the phone's own zone`() {
        val utc5 = java.time.ZoneOffset.ofHours(5)
        val en = java.util.Locale.ENGLISH
        assertEquals("22 Dec, 15:00", AssistantWords.whenOf("2026-12-22T10:00:00+00:00", en, is24 = true, zone = utc5))
        assertEquals(
            "22 Dec, 3:00 PM",
            AssistantWords.whenOf("2026-12-22T10:00:00Z", en, is24 = false, zone = utc5)?.replace('\u202F', ' ')
        )
        assertEquals("23 Dec, 02:30", AssistantWords.whenOf("2026-12-22T21:30:00+00:00", en, is24 = true, zone = utc5))
    }

    @Test
    fun `the arms come from the server's times, two minutes before until ten after, an armed one until its end`() {
        val at = 1_000_000_000_000L
        val iso = java.time.Instant.ofEpochMilli(at).atOffset(java.time.ZoneOffset.UTC).toString()
        val scheduled = Prep("p1", status = "scheduled", scheduledAt = iso)
        assertEquals(
            com.echoledger.mobile.assist.AssistHub.Armed("p1", at - PrepSession.ARM_EARLY_MS, at + PrepSession.ARM_WAIT_MS),
            PrepRules.armWindow(scheduled)
        )
        val until = java.time.Instant.ofEpochMilli(at + 60_000).atOffset(java.time.ZoneOffset.UTC).toString()
        assertEquals(
            com.echoledger.mobile.assist.AssistHub.Armed("p2", 0L, at + 60_000),
            PrepRules.armWindow(Prep("p2", status = "armed", armedUntil = until))
        )
        assertNull(PrepRules.armWindow(Prep("p3", status = "draft", scheduledAt = iso)))
        assertNull("no time to wait for", PrepRules.armWindow(Prep("p4", status = "scheduled")))
    }

    @Test
    fun `Coming up is the scheduled and armed preps and the drafts with something in them`() {
        val empty = Prep("d1", status = "draft", build = PrepBuild(status = "none"))
        val typed = Prep("d2", status = "draft", title = "Acme")
        val item = Prep("d3", status = "draft", items = listOf(PrepItem("i1", "cv", "text")))
        val built = Prep("d4", status = "draft", build = PrepBuild(status = "ready"))
        val list = listOf(
            Prep("s1", status = "scheduled"),
            empty,
            Prep("a1", status = "armed"),
            typed,
            item,
            built,
            Prep("x1", status = "done", title = "Old"),
            Prep("x2", status = "cancelled", title = "Gone")
        )
        assertEquals(listOf("s1", "a1", "d2", "d3", "d4"), PrepRules.comingUp(list).map { it.id })
        assertFalse("Get ready that never ran is no content", PrepRules.hasContent(empty))
    }

    @Test
    fun `photos are JPEG, PNG or WebP by their first bytes, and the share sheet offers only those`() {
        fun bytes(vararg b: Int) = ByteArray(b.size) { b[it].toByte() }
        assertEquals("image/jpeg", Attachments.photoType(bytes(0xFF, 0xD8, 0xFF, 0xE0)))
        assertEquals("image/png", Attachments.photoType(bytes(0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A)))
        assertEquals("image/webp", Attachments.photoType("RIFF\u0000\u0000\u0000\u0000WEBP".toByteArray()))
        assertNull("a HEIC", Attachments.photoType("\u0000\u0000\u0000\u0018ftypheic".toByteArray()))
        assertNull("a GIF", Attachments.photoType("GIF89a".toByteArray()))
        assertNull(Attachments.photoType(ByteArray(0)))
        // A photo of another kind is refused whatever its name says; a Word file named so is still read.
        assertNull(Attachments.typeOf("image/heic", "IMG_1.jpg"))
        assertNull(Attachments.typeOf("image/gif", "a.png"))
        assertEquals("image/jpeg", Attachments.typeOf("image/jpg", "a.jpg"))
        assertEquals(Attachments.DOCX, Attachments.typeOf("application/octet-stream", "CV.docx"))
        assertTrue(com.echoledger.mobile.share.ShareIntake.accepted("image/webp"))
        assertFalse(com.echoledger.mobile.share.ShareIntake.accepted("image/heic"))
        assertEquals(listOf("application/pdf", Attachments.DOCX, "image/jpeg", "image/png", "image/webp"), Attachments.SHARE_TYPES)
    }

    @Test
    fun `a saved prep opens with its own tier, a new one with the one kept from last time`() {
        val p = Prep.of(json(prepJson))!!
        val tiers = listOf(Tier.Light, Tier.Standard)
        assertEquals(Tier.Light, Tier.ofMode("fast"))
        assertEquals(Tier.Best, Tier.ofMode("deep"))
        assertNull(Tier.ofMode("other"))
        assertEquals(Tier.Light, PrepRules.firstTier(tiers, "standard", p.limits, p.copy(mode = "fast")))
        assertEquals(
            "its own mode wins over the one kept",
            Tier.Standard,
            PrepRules.firstTier(tiers, "light", p.limits, p.copy(mode = "balanced"))
        )
        assertEquals(
            "a tier the plan doesn't have: the default",
            Tier.Standard,
            PrepRules.firstTier(tiers, "light", p.limits, p.copy(mode = "deep"))
        )
        assertEquals(Tier.Light, PrepRules.firstTier(tiers, "light", p.limits, null))
    }

    @Test
    fun `practice starts at the question chosen, or asks only the chosen questions`() {
        val base = Prep.of(json(prepJson))!!
        val q = { text: String -> PrepResult.PreparedQuestion(text, "Answer to $text", "role", false) }
        val p = base.copy(
            build = base.build!!.copy(
                result = base.build!!.result!!.copy(questions = listOf(q("Why Acme?"), q(""), q("Your weakness?"), q("Salary?")))
            )
        )
        // Practice this: the second question with words, said first in the brief and put first, the ones before it after.
        assertEquals("Your weakness?", PrepContext.preparedQuestionAt(p, 1))
        assertNull(PrepContext.preparedQuestionAt(p, 9))
        val from = PrepContext.of(p, null, com.echoledger.mobile.assist.PracticeFrom(question = 1))
        assertTrue(
            from.first["brief"]!!.jsonObject["instructions"]!!.jsonPrimitive.content.endsWith(
                "Start the practice with this question: Your weakness?"
            )
        )
        val asked = (from.prepared!!["prep"]!!.jsonObject["questions"] as JsonArray).map { it.jsonObject["q"]!!.jsonPrimitive.content }
        assertEquals(listOf("Your weakness?", "Salary?", "Why Acme?"), asked)
        // From the beginning: nothing said, nothing moved.
        val plain = PrepContext.of(p, null)
        assertEquals(p.instructions, plain.first["brief"]!!.jsonObject["instructions"]!!.jsonPrimitive.content)
        // Practice these again: those questions only, the preparation kept.
        val chosen = listOf(
            com.echoledger.mobile.assist.PracticeQuestion("Salary?", "Fair for the role.", "prepared"),
            com.echoledger.mobile.assist.PracticeQuestion("  ", "x", "likely")
        )
        val again = PrepContext.of(p, null, com.echoledger.mobile.assist.PracticeFrom(questions = chosen)).prepared!!["prep"]!!.jsonObject
        assertEquals(listOf("Salary?"), (again["questions"] as JsonArray).map { it.jsonObject["q"]!!.jsonPrimitive.content })
        assertEquals("## Your preparation", again["pack"]!!.jsonPrimitive.content)
        // Without a prep: the questions alone, and no brief to send.
        val alone = PrepContext.chosen(chosen)
        assertTrue(alone.first.isEmpty())
        assertEquals(1, (alone.prepared!!["prep"]!!.jsonObject["questions"] as JsonArray).size)
        assertEquals(
            40,
            PrepContext.practiceQuestions(
                listOf(com.echoledger.mobile.assist.PracticeQuestion("Q", "", "t".repeat(90)))
            ).single().type.length
        )
    }
}
