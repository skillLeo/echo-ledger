package com.echoledger.mobile.madad.agreed

import android.content.Intent
import android.graphics.BitmapFactory
import android.net.Uri
import androidx.core.content.IntentCompat
import androidx.work.WorkManager
import androidx.work.testing.WorkManagerTestInitHelper
import com.echoledger.mobile.madad.SavedCall
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.awaitJobOver
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.V2Testing
import java.io.File
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.GraphicsMode

/** The picture's file and the share sheet, and what the server is asked. */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class ShareDoorTest : AppTest() {
    private val card = cardOf(DealNow(SavedCall.at("ar", SavedCall.AGREED).agreed, "ar", "en", "James"), SavedCall.words("en").texts)!!
    private val door by lazy { ShareDoor(app) }
    private val root get() = ShareDoor.root(app)

    @Before
    fun freshFileProvider() = V2Testing.freshFileProvider()

    private fun files() = root.walkTopDown().filter(File::isFile).toList()

    @Test
    fun `the picture lies in the cache under its day alone, and the share sheet can read it`() = runBlocking {
        val uri = door.picture(card)!!
        val file = files().single()
        assertEquals("agreement-2026-12-22.png", file.name)
        assertTrue(file.startsWith(app.cacheDir))
        assertEquals("content", uri.scheme)
        assertEquals("image/png", app.contentResolver.getType(uri))
        assertFalse("James" in "$uri")
        val seen = app.contentResolver.openInputStream(uri)!!.use { it.readBytes() }
        assertTrue(BitmapFactory.decodeByteArray(seen, 0, seen.size).run { width > 1_000 && height > 500 })
        assertFalse("no text beside the pixels", listOf("tEXt", "iTXt", "zTXt", "eXIf").any { it in String(seen, Charsets.ISO_8859_1) })
        door.picture(card)
        assertEquals("a sheet that is still open keeps its own", 2, files().map { it.parent }.distinct().size)
    }

    @Test
    fun `it is deleted after a day, also when nobody sends another one`() = runBlocking {
        door.picture(card)
        val work = WorkManager.getInstance(app).getWorkInfosByTag(OldCardsWorker::class.java.name).get().single()
        assertEquals(ShareDoor.KEEP_MS, work.initialDelayMillis)
        val driver = WorkManagerTestInitHelper.getTestDriver(app)!!
        root.listFiles()!!.single().setLastModified(System.currentTimeMillis() - ShareDoor.KEEP_MS - 1_000)
        driver.setInitialDelayMet(work.id)
        pumpUntil("the picture is deleted") { files().isEmpty() }
        awaitJobOver(work.id)
    }

    @Test
    fun `a new card clears the old ones away and leaves today's`() = runBlocking {
        door.picture(card)
        root.listFiles()!!.single().setLastModified(System.currentTimeMillis() - ShareDoor.KEEP_MS - 1_000)
        door.picture(card)
        door.picture(card)
        assertEquals(2, files().size)
    }

    private fun shared(): Intent {
        val chooser = shadowOf(app).nextStartedActivity
        assertEquals(Intent.ACTION_CHOOSER, chooser.action)
        return IntentCompat.getParcelableExtra(chooser, Intent.EXTRA_INTENT, Intent::class.java)!!
    }

    @Test
    fun `the share sheet gets the picture with the text, and only the text when there is none`() {
        val uri = Uri.parse("content://${app.packageName}.exports/agreed/x/agreement-2026-12-22.png")
        assertTrue(door.open(uri, "Hi James.\nhttps://transcript.example/m/a/abc"))
        shared().run {
            assertEquals(Intent.ACTION_SEND, action)
            assertEquals("image/png", type)
            assertEquals(uri, IntentCompat.getParcelableExtra(this, Intent.EXTRA_STREAM, Uri::class.java))
            assertEquals("Hi James.\nhttps://transcript.example/m/a/abc", getStringExtra(Intent.EXTRA_TEXT))
            assertTrue(flags and Intent.FLAG_GRANT_READ_URI_PERMISSION != 0)
            assertNull("the person picks where it goes", `package`)
        }
        assertTrue(door.open(null, "only the text"))
        shared().run {
            assertEquals("text/plain", type)
            assertFalse(hasExtra(Intent.EXTRA_STREAM))
        }
    }

    @Test
    fun `the server is asked for this call's agreement, its page and one address`() = runBlocking {
        val api = ApiClient(server.baseUrl, emptyList(), token = "t")
        assertNull("nothing is saved yet", api.callAgreement("01J0000000000000000000CALL"))
        val saved =
            """{"data":{"agreement":"01J00000000000000000AGREED","version":2,"langs":["en","ar"],"agreed_at":"2026-12-22T08:09:32.000000Z","taken_back":false}}"""
        server.on("GET", "/api/madad/calls/01J0000000000000000000CALL/agreement", FakeServer.json(200, saved))
        assertEquals(
            SavedAgreement("01J00000000000000000AGREED", "2026-12-22T08:09:32.000000Z"),
            api.callAgreement("01J0000000000000000000CALL")
        )

        val links = "/api/madad/agreements/01J00000000000000000AGREED/links"
        val typed = "We said <b>40%</b> & no \\\"app\\\"\\nhttps://x.test"
        server.on(
            "GET",
            links,
            FakeServer.json(
                200,
                """{"data":{"state":"open","open":1,"ends_at":"2027-03-25T10:00:00+00:00","sent":{"version":2,"at":"2026-12-25T10:00:00+00:00"},"first_yes":null,"answers":[{"version":2,"answer":"different","line":1,"words":"$typed","at":"2026-12-25T13:20:00+00:00"}]}}"""
            )
        )
        val news = api.agreementPage("01J00000000000000000AGREED").news()!!
        assertEquals("We said <b>40%</b> & no \"app\"\nhttps://x.test", news.words)

        server.on(
            "POST",
            links,
            FakeServer.json(201, """{"data":{"url":"https://transcript.example/m/a/abc","ends_at":"2027-03-25T10:00:00+00:00"}}""")
        )
        val address = api.agreementAddress("01J00000000000000000AGREED", "press-1")
        assertEquals("https://transcript.example/m/a/abc", address.url)
        assertFalse("it never gets into a log by its name", "transcript.example" in "$address")
        val asked = Json.parseToJsonElement(server.requestsTo("POST", links).single().bodyText()).jsonObject
        assertEquals("press-1", asked.getValue("client_ref").jsonPrimitive.content)

        server.on("POST", links, FakeServer.json(409, """{"message":"Taken back.","code":"link_taken_back"}"""))
        try {
            api.agreementAddress("01J00000000000000000AGREED", "press-1")
            fail("a refusal is no address")
        } catch (e: ApiException) {
            assertEquals("link_taken_back", e.code)
        }
    }
}
